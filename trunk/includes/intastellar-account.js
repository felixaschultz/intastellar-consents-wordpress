/* Connect the site to an Intastellar account with the "Sign in with Intastellar" SDK (login.js). */
(function () {
    var config = window.intastellarAccount;
    if (!config) return;

    function status(message, isError) {
        var el = document.getElementById("intastellarAccountStatus");
        if (!el) return;
        el.textContent = message;
        el.hidden = !message;
        el.classList.toggle("is-error", !!isError);
    }

    function readCookie(name) {
        var parts = ("; " + document.cookie).split("; " + name + "=");
        return parts.length === 2 ? decodeURIComponent(parts.pop().split(";").shift()) : "";
    }

    // The SDK leaves the account token in a cookie on this domain. It is only needed for the
    // one exchange below, so remove it right away.
    function clearSdkCookie() {
        if (typeof Intastellar !== "undefined") {
            Intastellar.accounts.id.logout();
        } else {
            document.cookie = "inta_acc=; expires=Thu, 01 Jan 1970 00:00:00 UTC; path=/; SameSite=Lax";
        }
    }

    // Named in data-login_callback; the SDK calls it once the account token is verified.
    window.intastellarAccountSignedIn = function () {
        var token = readCookie("inta_acc");
        if (!token) {
            status(config.i18n.failed, true);
            return;
        }
        status(config.i18n.connecting, false);

        var body = new FormData();
        body.append("action", "intastellar_account_connect");
        body.append("nonce", config.nonce);
        body.append("token", token);

        fetch(config.ajaxUrl, { method: "POST", body: body, credentials: "same-origin" })
            .then(function (response) { return response.json(); })
            .then(function (result) {
                clearSdkCookie();
                if (result.success) {
                    window.location.href = result.data.redirect;
                } else {
                    var data = result.data || {};
                    if (window.console) console.warn("Intastellar connect failed:", data.code, data.detail);
                    // The code identifies the failing step for support; the message is for the admin.
                    status((data.message || config.i18n.failed) + (data.code ? " (" + data.code + ")" : ""), true);
                }
            })
            .catch(function () {
                clearSdkCookie();
                status(config.i18n.failed, true);
            });
    };

    window.addEventListener("DOMContentLoaded", function () {
        if (!document.getElementById("intastellarSignin")) return;
        if (typeof Intastellar === "undefined") {
            status(config.i18n.unavailable, true);
            return;
        }
        Intastellar.accounts.id.renderButton("intastellarSignin", { theme: "light" });
    });
})();
