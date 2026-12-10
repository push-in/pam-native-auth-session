package dev.pam.authsession

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

class CallbackSchemeTest {
    @Test
    fun appSchemesPassTheSyntaxRule() {
        for (scheme in listOf("myapp", "com.example.app", "my-app+dev", "A1")) {
            assertTrue(scheme, CallbackScheme.syntaxAllowed(scheme))
        }
    }

    @Test
    fun webAndSystemSchemesNeverPass() {
        val refused = listOf(
            "http", "HTTPS", "https", "file", "content", "javascript", "data", "blob", "about",
            "intent", "tel", "sms", "mailto", "geo", "market", "", "1app", "my app", "myapp:", "my_app", "a".repeat(65),
        )
        for (scheme in refused) {
            assertFalse(scheme, CallbackScheme.syntaxAllowed(scheme))
        }
    }

    @Test
    fun theProbeIsTheRedirectUriWhenItIsOnTheScheme() {
        val url = "https://id.example.com/authorize?client_id=a&redirect_uri=myapp%3A%2F%2Foauth%2Fdone&state=s"
        assertEquals("myapp://oauth/done", CallbackScheme.probeUrl(url, "myapp"))
        assertEquals("myapp://oauth/done", CallbackScheme.probeUrl(url, "MyApp"))
    }

    @Test
    fun anotherRedirectUriOrNoneProbesTheBareScheme() {
        val https = "https://id.example.com/authorize?redirect_uri=https%3A%2F%2Fapp.example.com%2Fcb"
        assertEquals("myapp://callback", CallbackScheme.probeUrl(https, "myapp"))
        assertEquals("myapp://callback", CallbackScheme.probeUrl("https://id.example.com/authorize", "myapp"))
        assertEquals("myapp://callback", CallbackScheme.probeUrl("https://id.example.com/authorize?redirect_uri", "myapp"))
        assertEquals("myapp://callback", CallbackScheme.probeUrl("not a url", "myapp"))
    }

    @Test
    fun theCallbackMustBeOnTheScheme() {
        assertTrue(CallbackScheme.matches("myapp://oauth?code=c", "myapp"))
        assertTrue(CallbackScheme.matches("MYAPP:/oauth?code=c", "myapp"))
        assertFalse(CallbackScheme.matches("https://evil.example/?code=c", "myapp"))
        assertFalse(CallbackScheme.matches("myapp2://oauth", "myapp"))
        assertFalse(CallbackScheme.matches(null, "myapp"))
        assertFalse(CallbackScheme.matches("", "myapp"))
    }

    @Test
    fun authorizationUrlsAreHttpsOrLoopbackHttp() {
        for (url in listOf("https://id.example.com/authorize?a=b", "HTTPS://ID.EXAMPLE.COM/x", "http://localhost:8080/a", "http://127.0.0.1/a", "http://[::1]:9000/a", "http://10.0.2.2:8080/a")) {
            assertTrue(url, CallbackScheme.authorizationUrlAllowed(url))
        }
        for (url in listOf("http://id.example.com/a", "http://10.0.2.3/a", "ftp://id.example.com/a", "https:///a", "https://user:secret@id.example.com/a", "javascript:alert(1)", "not a url", "")) {
            assertFalse(url, CallbackScheme.authorizationUrlAllowed(url))
        }
    }
}
