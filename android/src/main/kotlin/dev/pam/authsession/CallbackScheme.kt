package dev.pam.authsession

import java.net.URI
import java.net.URLDecoder
import java.util.Locale

/**
 * The callback scheme rule, without Android types so it runs in plain JVM tests.
 * A session may only end on one of the app's own URL schemes: never a web or
 * system scheme, and one the app's manifest routes to its own activity, which
 * [AuthSessionModule] asks the package manager about with [probeUrl].
 */
internal object CallbackScheme {
    private val SYNTAX = Regex("^[A-Za-z][A-Za-z0-9+.-]{0,63}$")

    /** The same list as AuthSession::REFUSED_SCHEMES in PHP. */
    private val REFUSED = setOf(
        "http", "https", "file", "content", "javascript", "data", "blob", "about",
        "intent", "tel", "sms", "mailto", "geo", "market",
    )

    /** The same list as AuthSession::LOOPBACK_HOSTS in PHP. */
    private val LOOPBACK_HOSTS = setOf("localhost", "127.0.0.1", "[::1]", "10.0.2.2")

    /** An https authorization URL, or http on the loopback or the emulator's host alias, as in PHP. */
    fun authorizationUrlAllowed(url: String): Boolean {
        val uri = runCatching { URI(url) }.getOrNull() ?: return false
        val host = uri.host?.lowercase(Locale.ROOT)
        if (host.isNullOrEmpty() || uri.rawUserInfo != null) return false
        return when (uri.scheme?.lowercase(Locale.ROOT)) {
            "https" -> true
            "http" -> host in LOOPBACK_HOSTS
            else -> false
        }
    }

    fun syntaxAllowed(scheme: String): Boolean =
        SYNTAX.matches(scheme) && scheme.lowercase(Locale.ROOT) !in REFUSED

    /**
     * The URL to resolve against the app's own activities: the authorization
     * request's redirect_uri when it is on [scheme] (so an intent filter with a
     * host or path prefix matches), otherwise `scheme://callback`.
     */
    fun probeUrl(authorizeUrl: String, scheme: String): String {
        val redirect = redirectUri(authorizeUrl)
        val redirectScheme = redirect?.let { runCatching { URI(it).scheme }.getOrNull() }
        return if (redirect != null && redirectScheme.equals(scheme, ignoreCase = true)) redirect else "$scheme://callback"
    }

    /** True when [url] is on [scheme], compared without case like URI schemes. */
    fun matches(url: String?, scheme: String): Boolean {
        if (url.isNullOrEmpty()) return false
        val actual = runCatching { URI(url).scheme }.getOrNull() ?: url.substringBefore(':', "")
        return actual.equals(scheme, ignoreCase = true)
    }

    private fun redirectUri(authorizeUrl: String): String? {
        val query = runCatching { URI(authorizeUrl).rawQuery }.getOrNull() ?: return null
        return query.split('&')
            .map { it.split('=', limit = 2) }
            .firstOrNull { it[0] == "redirect_uri" && it.size == 2 }
            ?.let { URLDecoder.decode(it[1], "UTF-8") }
    }
}
