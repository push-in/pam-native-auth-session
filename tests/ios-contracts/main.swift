// Contract tests for the Foundation-only part of the iOS module (answers, the
// callback scheme rule, the authorization URL rule), on any Swift toolchain:
//   swiftc ios/Sources/AuthSessionAnswer.swift tests/ios-contracts/main.swift -o contracts && ./contracts
import Foundation

var failures = 0
var checks = 0

func expect<T: Equatable>(_ actual: T, _ expected: T, _ what: String, line: Int = #line) {
    checks += 1
    if actual != expected {
        failures += 1
        print("FAIL line \(line), \(what): expected \(expected), got \(actual)")
    }
}

let info: [String: Any] = [
    "CFBundleURLTypes": [
        ["CFBundleURLName": "dev.pam.native.diagnostics", "CFBundleURLSchemes": ["pam-diagnostics"]],
        ["CFBundleURLName": "com.example.app", "CFBundleURLSchemes": ["MyApp", "com.example.app"]],
    ],
]
let schemes = CallbackScheme.appSchemes(info)
expect(schemes, ["MyApp", "com.example.app"], "the app schemes, without the diagnostics one")
expect(CallbackScheme.appSchemes(nil), [], "no Info.plist")

// Criterion 3 of push-in/pam-team#466: only the app's own scheme.
expect(CallbackScheme.allowed("myapp", appSchemes: schemes), true, "own scheme, other case")
expect(CallbackScheme.allowed("com.example.app", appSchemes: schemes), true, "own reverse-DNS scheme")
for refused in ["https", "http", "tel", "pam-diagnostics", "otherapp", "file", "javascript", "", "my app", "myapp:"] {
    expect(CallbackScheme.allowed(refused, appSchemes: schemes), false, "refused \(refused)")
}
expect(CallbackScheme.allowed("https", appSchemes: ["https"]), false, "a web scheme even when the app lists it")

for url in ["https://id.example.com/authorize?a=b", "HTTPS://ID.EXAMPLE.COM/x", "http://localhost:8080/a", "http://127.0.0.1/a", "http://[::1]:9000/a", "http://10.0.2.2:8080/a"] {
    expect(CallbackScheme.authorizationURL(url) != nil, true, "allowed \(url)")
}
for url in ["http://id.example.com/a", "http://10.0.2.3/a", "ftp://id.example.com/a", "javascript:alert(1)", "not a url", ""] {
    expect(CallbackScheme.authorizationURL(url) == nil, true, "refused \(url)")
}

// Completion handler mapping.
let callback = URL(string: "MYAPP://oauth?code=c&state=s")!
expect(AuthSessionAnswer.finished(callback: callback, error: nil, scheme: "myapp"), .completed(callback), "completed, scheme without case")
expect(AuthSessionAnswer.finished(callback: URL(string: "https://evil.example/?code=c")!, error: nil, scheme: "myapp"), .unavailable("unexpectedError"), "callback on another scheme")
expect(AuthSessionAnswer.finished(callback: nil, error: nil, scheme: "myapp"), .unavailable("unexpectedError"), "neither URL nor error")
let domain = AuthSessionAnswer.sessionErrorDomain
expect(AuthSessionAnswer.finished(callback: nil, error: NSError(domain: domain, code: 1), scheme: "myapp"), .cancelled, "canceledLogin")
expect(AuthSessionAnswer.finished(callback: nil, error: NSError(domain: domain, code: 2), scheme: "myapp"), .unavailable("noScreen"), "presentationContextNotProvided")
expect(AuthSessionAnswer.finished(callback: nil, error: NSError(domain: domain, code: 3), scheme: "myapp"), .unavailable("noScreen"), "presentationContextInvalid")
expect(AuthSessionAnswer.finished(callback: nil, error: NSError(domain: domain, code: 99), scheme: "myapp"), .unavailable("unexpectedError"), "unknown session code")
expect(AuthSessionAnswer.finished(callback: callback, error: NSError(domain: NSURLErrorDomain, code: -1009), scheme: "myapp"), .unavailable("unexpectedError"), "another domain wins over a URL")
expect(AuthSessionAnswer.Status.completed.rawValue, 1, "Completed wire value")
expect(AuthSessionAnswer.Status.invalidArguments.rawValue, 4, "InvalidArguments wire value")

print("\(checks - failures) passed, \(failures) failed")
exit(failures == 0 ? 0 : 1)
