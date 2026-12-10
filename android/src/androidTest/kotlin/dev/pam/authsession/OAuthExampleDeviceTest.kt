package dev.pam.authsession

import android.content.Intent
import android.os.SystemClock
import androidx.test.ext.junit.runners.AndroidJUnit4
import androidx.test.platform.app.InstrumentationRegistry
import androidx.test.uiautomator.By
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
 * app's buttons and status line by their text.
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
        context.startActivity(launch!!.addFlags(Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_ACTIVITY_CLEAR_TASK))
        assertTrue("the example did not show its sign-in screen", device.wait(Until.hasObject(By.text("Sign in")), BOOT_MILLIS))
    }

    @Test
    fun signsInWithPkceAndTheAppReceivesTheCode() {
        val before = successfulExchanges()
        device.findObject(By.text("Sign in")).click()
        allowOnTheProviderPage()
        assertStatus("Signed in as dev@example.com", FLOW_MILLIS)
        assertEquals("the server saw one more exchange with every check passed", before + 1, successfulExchanges())
    }

    @Test
    fun closingThePageIsCancelledWithinOneSecondAndASecondSessionWorks() {
        device.findObject(By.text("Sign in")).click()
        assertTrue("the provider page did not open", device.wait(Until.hasObject(By.text("Allow")), FLOW_MILLIS))
        val pressed = SystemClock.elapsedRealtime()
        device.pressBack()
        assertStatus("Cancelled", CANCEL_MILLIS)
        val elapsed = SystemClock.elapsedRealtime() - pressed
        assertTrue("Cancelled took $elapsed ms", elapsed <= CANCEL_MILLIS)

        device.findObject(By.text("Sign in")).click()
        allowOnTheProviderPage()
        assertStatus("Signed in as dev@example.com", FLOW_MILLIS)
    }

    @Test
    fun anotherAppsSchemeIsRefusedWithoutOpeningAnything() {
        device.findObject(By.text("Use another app's scheme")).click()
        assertStatus("InvalidArguments invalidScheme", FLOW_MILLIS)
        assertEquals("the app stayed in front", app, device.currentPackageName)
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
    }
}
