package dev.pam.authsession

import android.app.Activity
import android.content.Context
import android.content.Intent
import android.net.Uri
import android.os.Handler
import android.os.Looper
import androidx.browser.auth.AuthTabIntent
import androidx.browser.customtabs.CustomTabsClient
import androidx.browser.customtabs.CustomTabsIntent
import androidx.core.app.OnNewIntentProvider
import androidx.core.util.Consumer
import dev.pam.nativeapp.ActivityResultHost
import dev.pam.nativeapp.modules.ModuleCompletion
import dev.pam.nativeapp.modules.ModuleResultStatus
import dev.pam.nativeapp.modules.NativeModule
import dev.pam.nativeapp.protocol.WireMap
import dev.pam.nativeapp.protocol.WireValue

/**
 * The `auth-session` module behind AuthSession::start() on Android. It opens the
 * authorization URL in an Auth Tab (androidx.browser, Chrome 137+), which hands
 * the redirect back as an activity result. With a browser that has no Auth Tab,
 * it opens a Custom Tab and takes the redirect from the app's own deep link
 * (PAM Native's activity is singleTask, so it arrives as a new intent); closing
 * the tab without it is Cancelled.
 *
 * Nothing runs until PHP asks, one session at a time, and the callback URL goes
 * only to the caller: the module keeps no URL, code or token.
 */
class AuthSessionModule(context: Context) : NativeModule {
    private val activity = context as? Activity
    private val main = Handler(Looper.getMainLooper())

    /** The session waiting for its end; touched on the main thread only. */
    private var open: OpenSession? = null

    override fun invoke(method: String, payload: ByteArray, completion: ModuleCompletion) {
        if (method != "start") {
            completion.complete(ModuleResultStatus.FAILURE, "Unknown auth-session method $method".toByteArray())
            return
        }
        val request = try {
            Request.decode(payload)
        } catch (error: IllegalArgumentException) {
            completion.complete(ModuleResultStatus.FAILURE, "Invalid auth-session payload".toByteArray())
            return
        }
        main.post { start(request, completion) }
    }

    private fun start(request: Request, completion: ModuleCompletion) {
        val answer = refusal(request)
        if (answer != null) {
            completion.complete(ModuleResultStatus.SUCCESS, answer.encode())
            return
        }
        val screen = activity!!
        val browser = CustomTabsClient.getPackageName(screen, emptyList())
            ?: return completion.complete(ModuleResultStatus.SUCCESS, AuthSessionAnswer.unavailable(AuthSessionAnswer.NO_BROWSER).encode())
        val session = OpenSession(request.callbackScheme, completion)
        open = session
        try {
            if (CustomTabsClient.isAuthTabSupported(screen, browser)) {
                launchAuthTab(screen, browser, request, session)
            } else {
                launchCustomTab(screen, browser, request, session)
            }
        } catch (error: RuntimeException) {
            // ActivityNotFoundException and SecurityException from a browser that
            // went away or refuses the intent.
            finish(session, AuthSessionAnswer.unavailable(AuthSessionAnswer.UNEXPECTED))
        }
    }

    /** The answer for a request that cannot open, or null when it may. */
    private fun refusal(request: Request): AuthSessionAnswer? {
        if (open != null) return AuthSessionAnswer.unavailable(AuthSessionAnswer.IN_PROGRESS)
        val screen = activity?.takeUnless { it.isFinishing || it.isDestroyed }
        val host = screen as? ActivityResultHost
        if (host == null || !host.isActivityResultHostActive) return AuthSessionAnswer.unavailable(AuthSessionAnswer.NO_SCREEN)
        if (!CallbackScheme.authorizationUrlAllowed(request.url)) return AuthSessionAnswer.invalid(AuthSessionAnswer.INVALID_URL)
        if (!CallbackScheme.syntaxAllowed(request.callbackScheme) || !ownsScheme(screen, request)) {
            return AuthSessionAnswer.invalid(AuthSessionAnswer.INVALID_SCHEME)
        }
        return null
    }

    /** The app routes the callback to one of its own activities (pam-native.json `android.deepLinks`). */
    private fun ownsScheme(screen: Activity, request: Request): Boolean {
        val probe = Intent(Intent.ACTION_VIEW, Uri.parse(CallbackScheme.probeUrl(request.url, request.callbackScheme)))
            .addCategory(Intent.CATEGORY_BROWSABLE)
            .setPackage(screen.packageName)
        return screen.packageManager.queryIntentActivities(probe, 0).isNotEmpty()
    }

    private fun launchAuthTab(screen: Activity, browser: String, request: Request, session: OpenSession) {
        val ephemeral = request.ephemeral && CustomTabsClient.isEphemeralBrowsingSupported(screen, browser)
        val intent = AuthTabIntent.Builder().setEphemeralBrowsingEnabled(ephemeral).build().intent
            .setPackage(browser)
            .setData(Uri.parse(request.url))
            .putExtra(AuthTabIntent.EXTRA_REDIRECT_SCHEME, request.callbackScheme)
        (screen as ActivityResultHost).launchForResult(intent) { code, data ->
            // AuthTabIntent.AuthenticateUserResultContract's mapping, without the
            // androidx.activity types the plugin does not compile against.
            val url = data?.data?.toString()
            finish(
                session,
                when (code) {
                    AuthTabIntent.RESULT_OK ->
                        if (CallbackScheme.matches(url, session.scheme)) {
                            AuthSessionAnswer.completed(url!!)
                        } else {
                            AuthSessionAnswer.unavailable(AuthSessionAnswer.UNEXPECTED)
                        }
                    AuthTabIntent.RESULT_CANCELED -> AuthSessionAnswer.cancelled
                    else -> AuthSessionAnswer.unavailable(AuthSessionAnswer.UNEXPECTED)
                },
            )
        }
    }

    private fun launchCustomTab(screen: Activity, browser: String, request: Request, session: OpenSession) {
        val ephemeral = request.ephemeral && CustomTabsClient.isEphemeralBrowsingSupported(screen, browser)
        val intent = CustomTabsIntent.Builder().setEphemeralBrowsingEnabled(ephemeral).build().intent
            .setPackage(browser)
            .setData(Uri.parse(request.url))
        val redirects = screen as? OnNewIntentProvider
        val listener = Consumer<Intent> { received ->
            val url = received.dataString
            if (open === session && CallbackScheme.matches(url, session.scheme)) {
                finish(session, AuthSessionAnswer.completed(url!!))
            }
        }
        redirects?.addOnNewIntentListener(listener)
        session.release = { redirects?.removeOnNewIntentListener(listener) }
        (screen as ActivityResultHost).launchForResult(intent) { _, _ ->
            // The tab ends either way: closed by the person, or cleared from the
            // task when the redirect brought the app's activity back. The redirect's
            // new intent may be delivered just after this result, so wait for it.
            main.postDelayed({ finish(session, AuthSessionAnswer.cancelled) }, REDIRECT_GRACE_MILLIS)
        }
    }

    /** Ends [session] once; later calls (the grace timer after a redirect) do nothing. */
    private fun finish(session: OpenSession, answer: AuthSessionAnswer) {
        if (open !== session) return
        open = null
        session.release()
        session.completion.complete(ModuleResultStatus.SUCCESS, answer.encode())
    }

    private class OpenSession(val scheme: String, val completion: ModuleCompletion) {
        var release: () -> Unit = {}
    }

    private class Request(val url: String, val callbackScheme: String, val ephemeral: Boolean) {
        companion object {
            fun decode(payload: ByteArray): Request {
                val values = WireMap.decode(payload)
                val url = (values["url"] as? WireValue.Text)?.value
                val scheme = (values["callbackScheme"] as? WireValue.Text)?.value
                require(url != null && scheme != null) { "url and callbackScheme are required" }
                return Request(url, scheme, (values["ephemeral"] as? WireValue.Flag)?.value ?: false)
            }
        }
    }

    private companion object {
        const val REDIRECT_GRACE_MILLIS = 400L
    }
}
