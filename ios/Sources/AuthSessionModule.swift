import AuthenticationServices
import Foundation
import PamNative
import UIKit

/// The `auth-session` module behind AuthSession::start() on iOS:
/// ASWebAuthenticationSession over the app's window. Nothing runs until PHP asks,
/// one session at a time, and the callback URL goes only to the caller: the module
/// keeps no URL, code or token.
public final class AuthSessionModule: NSObject, NativeModule, @unchecked Sendable {
    /// The open session, retained until it ends; main thread only.
    @MainActor private var session: ASWebAuthenticationSession?

    override public init() {}

    public func invoke(method: String, payload: Data, completion: @escaping ModuleCompletion) {
        guard method == "start" else {
            completion(.failure, Data("Unknown auth-session method \(method)".utf8))
            return
        }
        let url: String
        let scheme: String
        let ephemeral: Bool
        do {
            let values = try WireMap.decode(payload)
            guard case let .text(text)? = values["url"], case let .text(callback)? = values["callbackScheme"] else {
                completion(.failure, Data("Invalid auth-session payload".utf8))
                return
            }
            url = text
            scheme = callback
            if case let .flag(flag)? = values["ephemeral"] { ephemeral = flag } else { ephemeral = false }
        } catch {
            completion(.failure, Data("Invalid auth-session payload".utf8))
            return
        }
        Task { @MainActor in
            self.start(url, scheme: scheme, ephemeral: ephemeral) { answer in
                do {
                    completion(.success, try Self.encode(answer))
                } catch {
                    completion(.failure, Data("Cannot encode the auth session answer".utf8))
                }
            }
        }
    }

    @MainActor
    private func start(_ text: String, scheme: String, ephemeral: Bool, reply: @escaping (AuthSessionAnswer) -> Void) {
        guard session == nil else { return reply(.unavailable(AuthSessionAnswer.inProgress)) }
        guard let url = CallbackScheme.authorizationURL(text) else { return reply(.invalid(AuthSessionAnswer.invalidURL)) }
        guard CallbackScheme.allowed(scheme, appSchemes: CallbackScheme.appSchemes(Bundle.main.infoDictionary)) else {
            return reply(.invalid(AuthSessionAnswer.invalidScheme))
        }
        guard Self.anchor() != nil else { return reply(.unavailable(AuthSessionAnswer.noScreen)) }
        let finish: (URL?, Error?) -> Void = { [weak self] callback, error in
            Task { @MainActor in
                self?.session = nil
                reply(AuthSessionAnswer.finished(callback: callback, error: error, scheme: scheme))
            }
        }
        let opened: ASWebAuthenticationSession
        if #available(iOS 17.4, *) {
            opened = ASWebAuthenticationSession(url: url, callback: .customScheme(scheme), completionHandler: finish)
        } else {
            opened = ASWebAuthenticationSession(url: url, callbackURLScheme: scheme, completionHandler: finish)
        }
        opened.presentationContextProvider = self
        opened.prefersEphemeralWebBrowserSession = ephemeral
        session = opened
        if !opened.start() {
            session = nil
            reply(.unavailable(AuthSessionAnswer.unexpected))
        }
    }

    @MainActor
    private static func anchor() -> UIWindow? {
        let windows = UIApplication.shared.connectedScenes
            .compactMap { $0 as? UIWindowScene }
            .filter { $0.activationState == .foregroundActive || $0.activationState == .foregroundInactive }
            .flatMap(\.windows)
        return windows.first(where: \.isKeyWindow) ?? windows.first(where: { !$0.isHidden })
    }

    private static func encode(_ answer: AuthSessionAnswer) throws -> Data {
        var values: [String: WireValue] = ["status": .integer(answer.status.rawValue)]
        if let url = answer.url { values["url"] = .text(url) }
        if let error = answer.error { values["error"] = .text(error) }
        return try WireMap.encode(values)
    }
}

extension AuthSessionModule: ASWebAuthenticationPresentationContextProviding {
    public func presentationAnchor(for session: ASWebAuthenticationSession) -> ASPresentationAnchor {
        MainActor.assumeIsolated { Self.anchor() ?? ASPresentationAnchor() }
    }
}
