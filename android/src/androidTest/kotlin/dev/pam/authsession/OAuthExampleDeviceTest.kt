package dev.pam.authsession

import android.content.Intent
import android.os.SystemClock
import android.view.KeyEvent
import androidx.test.ext.junit.runners.AndroidJUnit4
import androidx.test.platform.app.InstrumentationRegistry
import androidx.test.uiautomator.By
import androidx.test.uiautomator.BySelector
import androidx.test.uiautomator.UiDevice
import androidx.test.uiautomator.Until
import org.json.JSONObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test
import org.junit.runner.RunWith
import java.net.HttpURLConnection
import java.net.URL

/**
 * Criteria 1 to 3 of push-in/pam-team#466 on a device: drives the example app
 * (examples/oauth/app, installed by CI) against the example OAuth server
 * (examples/oauth/idp on the computer running the emulator, 10.0.2.2:8765).
 * PAM Native's testId is not visible to UiAutomator, so the test finds the
 * app's buttons and status line by their text. Every test starts from a cold
 * start of the example: the screen a previous test left also has "Sign in".
 */
@RunWith(AndroidJUnit4::class)
class OAuthExampleDeviceTest {
    private val instrumentation = InstrumentationRegistry.getInstrumentation()
    private val device = UiDevice.getInstance(instrumentation)
    private val arguments = InstrumentationRegistry.getArguments()
    private val app = arguments.getString("exampleApp") ?: "dev.pam.examples.oauth.debug"
    private val idp = arguments.getString("idp") ?: "http://10.0.2.2:8765"

    @Before
    fun launchTheExample() {
        val context = instrumentation.context
        val launch = context.packageManager.getLaunchIntentForPackage(app)
        assertNotNull("the example app $app is not installed", launch)
        device.executeShellCommand("am force-stop $app")
        context.startActivity(launch!!.addFlags(Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_ACTIVITY_CLEAR_TASK))
        assertTrue("the example did not show its sign-in screen", device.wait(Until.hasObject(By.text("Signed out")), BOOT_MILLIS))
    }

    @Test
    fun signsInWithPkceAndTheAppReceivesTheCode() {
        val before = successfulExchanges()
        press("Sign in")
        allowOnTheProviderPage()
        assertStatus("Signed in as dev@example.com", FLOW_MILLIS)
        assertEquals("the server saw one more exchange with every check passed", before + 1, successfulExchanges())
    }

    @Test
    fun closingThePageIsCancelledWithinOneSecondAndASecondSessionWorks() {
        press("Sign in")
        assertTrue("the provider page did not open", device.wait(Until.hasObject(By.text("Allow")), FLOW_MILLIS))
        device.waitForIdle()
        val pressed = pressBackNow()
        val elapsed = millisUntil(By.text("Cancelled"), pressed, GIVE_UP_MILLIS)
        assertNotNull("the status never became \"Cancelled\"", elapsed)
        assertTrue("Cancelled took $elapsed ms after BACK", elapsed!! <= CANCEL_MILLIS)

        press("Sign in")
        allowOnTheProviderPage()
        assertStatus("Signed in as dev@example.com", FLOW_MILLIS)
    }

    @Test
    fun anotherAppsSchemeIsRefusedWithoutOpeningAnything() {
        press("Use another app's scheme")
        assertStatus("InvalidArguments invalidScheme", FLOW_MILLIS)
        assertEquals("the app stayed in front", app, device.currentPackageName)
    }

    private fun press(text: String) {
        val button = device.wait(Until.findObject(By.text(text)), FLOW_MILLIS)
        assertNotNull("no \"$text\" on screen; in front: ${device.currentPackageName}", button)
        button.click()
    }

    /**
     * Injects BACK and returns the moment its key-up was delivered.
     * UiDevice.pressBack() returns only after waiting up to 1 s for a window
     * event and then for idle, which a timing taken around it would count.
     */
    private fun pressBackNow(): Long {
        val automation = instrumentation.uiAutomation
        val downTime = SystemClock.uptimeMillis()
        for (action in intArrayOf(KeyEvent.ACTION_DOWN, KeyEvent.ACTION_UP)) {
            val event = KeyEvent(downTime, SystemClock.uptimeMillis(), action, KeyEvent.KEYCODE_BACK, 0)
            assertTrue("BACK was not injected", automation.injectInputEvent(event, true))
        }
        return SystemClock.elapsedRealtime()
    }

    /** Milliseconds from [since] until [selector] is on screen (checked every 20 ms), or null after [giveUpMillis]. */
    private fun millisUntil(selector: BySelector, since: Long, giveUpMillis: Long): Long? {
        while (SystemClock.elapsedRealtime() - since <= giveUpMillis) {
            if (device.hasObject(selector)) return SystemClock.elapsedRealtime() - since
            SystemClock.sleep(20)
        }
        return null
    }

    private fun allowOnTheProviderPage() {
        val allow = device.wait(Until.findObject(By.text("Allow")), FLOW_MILLIS)
        assertNotNull("the provider page did not open; on screen: ${device.currentPackageName}", allow)
        allow.click()
    }

    private fun assertStatus(text: String, timeoutMillis: Long) {
        assertTrue("the status never became \"$text\"", device.wait(Until.hasObject(By.text(text)), timeoutMillis))
    }

    private fun successfulExchanges(): Int {
        val connection = URL("$idp/exchanges").openConnection() as HttpURLConnection
        try {
            val exchanges = JSONObject(connection.inputStream.bufferedReader().readText()).getJSONArray("exchanges")
            return (0 until exchanges.length()).count { index ->
                val checks = exchanges.getJSONObject(index)
                checks.keys().asSequence().all { checks.getBoolean(it) }
            }
        } finally {
            connection.disconnect()
        }
    }

    private companion object {
        const val BOOT_MILLIS = 60_000L
        const val FLOW_MILLIS = 30_000L
        const val CANCEL_MILLIS = 1_000L

        /** Waits past the limit, so a failure says how late "Cancelled" came. */
        const val GIVE_UP_MILLIS = 10_000L
    }
}
