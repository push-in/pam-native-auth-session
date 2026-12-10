import Foundation

/// The module's answer, in the wire values of pam-native.idl.json (AuthSessionResult),
/// and the rules that need no UIKit, so they run in tests on any Swift toolchain.
struct AuthSessionAnswer: Equatable {
    enum Status: Int64 {
        case completed = 1
        case cancelled = 2
        case unavailable = 3
        case invalidArguments = 4
    }

    /// The AuthSession::ERROR_* codes in PHP.
    static let invalidURL = "invalidUrl"
    static let invalidScheme = "invalidScheme"
    static let inProgress = "sessionInProgress"
    static let noScreen = "noScreen"
    static let unexpected = "unexpectedError"

    var status: Status
    var url: String?
    var error: String?

    static let cancelled = AuthSessionAnswer(status: .cancelled)

    static func completed(_ url: URL) -> AuthSessionAnswer {
        AuthSessionAnswer(status: .completed, url: url.absoluteString)
    }

    static func unavailable(_ error: String) -> AuthSessionAnswer {
        AuthSessionAnswer(status: .unavailable, error: error)
    }

    static func invalid(_ error: String) -> AuthSessionAnswer {
        AuthSessionAnswer(status: .invalidArguments, error: error)
    }

    /// ASWebAuthenticationSessionErrorDomain and its codes, by value so this file stays Foundation-only.
    static let sessionErrorDomain = "com.apple.AuthenticationServices.WebAuthenticationSession"
    static let canceledLogin = 1
    static let presentationContextNotProvided = 2
    static let presentationContextInvalid = 3

    /// The answer for the session's completion handler.
    static func finished(callback: URL?, error: Error?, scheme: String) -> AuthSessionAnswer {
        if let error {
            let failure = error as NSError
            guard failure.domain == sessionErrorDomain else { return .unavailable(unexpected) }
            switch failure.code {
            case canceledLogin: return .cancelled
            case presentationContextNotProvided, presentationContextInvalid: return .unavailable(noScreen)
            default: return .unavailable(unexpected)
            }
        }
        guard let callback, callback.scheme?.lowercased() == scheme.lowercased() else {
            return .unavailable(unexpected)
        }
        return .completed(callback)
    }
}

/// The callback scheme rule: one of the app's own URL schemes (`CFBundleURLTypes`,
/// from pam-native.json `ios.urlSchemes`), never a web or system scheme. The same rule
/// as pam-native-calls' CallDeepLink and as the Android module.
enum CallbackScheme {
    /// `CFBundleURLName` of the URL type the PAM Native host registers for its
    /// development diagnostics; a session never ends there.
    static let diagnosticsURLName = "dev.pam.native.diagnostics"

    /// The same list as AuthSession::REFUSED_SCHEMES in PHP.
    static let refused: Set<String> = [
        "http", "https", "file", "content", "javascript", "data", "blob", "about",
        "intent", "tel", "sms", "mailto", "geo", "market",
    ]

    static func allowed(_ scheme: String, appSchemes: [String]) -> Bool {
        guard scheme.range(of: "^[A-Za-z][A-Za-z0-9+.-]{0,63}$", options: .regularExpression) != nil,
              !refused.contains(scheme.lowercased()) else { return false }
        return appSchemes.contains { $0.lowercased() == scheme.lowercased() }
    }

    /// The app's URL schemes, from an Info.plist dictionary (`Bundle.main.infoDictionary`),
    /// without the host's diagnostics scheme.
    static func appSchemes(_ info: [String: Any]?) -> [String] {
        let types = info?["CFBundleURLTypes"] as? [[String: Any]] ?? []
        return types
            .filter { ($0["CFBundleURLName"] as? String) != diagnosticsURLName }
            .flatMap { $0["CFBundleURLSchemes"] as? [String] ?? [] }
    }

    /// An https authorization URL, or http on a loopback or emulator host address, as in PHP (AuthSession::LOOPBACK_HOSTS).
    static func authorizationURL(_ text: String) -> URL? {
        guard let url = URL(string: text), let host = url.host?.lowercased(), !host.isEmpty,
              let scheme = url.scheme?.lowercased() else { return nil }
        if scheme == "https" { return url }
        return scheme == "http" && ["localhost", "127.0.0.1", "::1", "[::1]", "10.0.2.2"].contains(host) ? url : nil
    }
}
