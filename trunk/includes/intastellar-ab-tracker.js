/**
 * Intastellar Consents – A/B test tracker.
 *
 * Counts, per visitor session, whether the banner was shown and which decision was made,
 * for the variant the Intastellar runtime assigned (window.INTA.experimentVariant).
 * It reads the runtime's dataLayer events instead of wrapping dataLayer.push, so it keeps
 * working when Google Tag Manager replaces push. Sends anonymous counts only.
 */
(function () {
    var config = window.intastellarABTracker;
    if (!config || !config.endpoint || !config.experimentId) return;

    var storagePrefix = "inta_exp_" + config.experimentId + "_wp_";
    var decisions = { accept_all: true, decline_all: true, save_settings: true };
    var scanned = 0;
    var startedAt = Date.now();
    var timer = null;

    function alreadySent(name) {
        try {
            return sessionStorage.getItem(storagePrefix + name) === "1";
        } catch (e) {
            return false;
        }
    }

    function markSent(name) {
        try {
            sessionStorage.setItem(storagePrefix + name, "1");
        } catch (e) {}
    }

    function send(event) {
        var variant = window.INTA && window.INTA.experimentVariant;
        if (variant !== "A" && variant !== "B") return false;

        var body = JSON.stringify({ experiment: config.experimentId, variant: variant, event: event });
        var sent = false;
        if (navigator.sendBeacon) {
            sent = navigator.sendBeacon(config.endpoint, new Blob([body], { type: "application/json" }));
        }
        if (!sent && window.fetch) {
            fetch(config.endpoint, {
                method: "POST",
                headers: { "Content-Type": "application/json" },
                body: body,
                credentials: "omit",
                keepalive: true
            }).catch(function () {});
        }
        return true;
    }

    function scan() {
        var dataLayer = window.dataLayer;
        if (Array.isArray(dataLayer)) {
            for (; scanned < dataLayer.length; scanned++) {
                var item = dataLayer[scanned];
                if (!item || typeof item !== "object") continue;

                if (item.event === "intastellar_consents_widget_visible" && !alreadySent("view")) {
                    if (send("view")) markSent("view");
                } else if (item.event === "intastellar_consent_decision" && decisions[item.decision_type] && alreadySent("view") && !alreadySent("decision")) {
                    if (send(item.decision_type)) markSent("decision");
                }
            }
        }

        // Done once the decision is counted, or if the banner never appeared (consent already stored).
        if (alreadySent("decision") || (!alreadySent("view") && Date.now() - startedAt > 60000)) {
            clearInterval(timer);
        }
    }

    timer = setInterval(scan, 500);
    window.addEventListener("pagehide", scan);
})();
