package dev.pam.authsession

import dev.pam.nativeapp.protocol.WireMap
import dev.pam.nativeapp.protocol.WireValue

/** The answer to AuthSession::start(), in the wire shape of pam-native.idl.json (AuthSessionResult). */
internal data class AuthSessionAnswer(val status: Long, val url: String? = null, val error: String? = null) {
    fun encode(): ByteArray {
        val values = mutableMapOf<String, WireValue>("status" to WireValue.Integer(status))
        url?.let { values["url"] = WireValue.Text(it) }
        error?.let { values["error"] = WireValue.Text(it) }
        return WireMap.encode(values)
    }

    companion object {
        const val COMPLETED = 1L
        const val CANCELLED = 2L
        const val UNAVAILABLE = 3L
        const val INVALID_ARGUMENTS = 4L

        const val INVALID_URL = "invalidUrl"
        const val INVALID_SCHEME = "invalidScheme"
        const val IN_PROGRESS = "sessionInProgress"
        const val NO_BROWSER = "noBrowser"
        const val NO_SCREEN = "noScreen"
        const val UNEXPECTED = "unexpectedError"

        fun completed(url: String) = AuthSessionAnswer(COMPLETED, url = url)

        val cancelled = AuthSessionAnswer(CANCELLED)

        fun unavailable(error: String) = AuthSessionAnswer(UNAVAILABLE, error = error)

        fun invalid(error: String) = AuthSessionAnswer(INVALID_ARGUMENTS, error = error)
    }
}
