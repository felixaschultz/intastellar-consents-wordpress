window.addEventListener("DOMContentLoaded", function () {
    /* Ask for review (on WordPress) banner & popup */
    (function () {
        var banner = document.getElementById("intastellarReviewBanner");
        var popup = document.getElementById("intastellarReviewPopup");
        var openBtn = document.getElementById("intastellarReviewOpenPopup");
        var directLink = document.getElementById("intastellarReviewDirect");
        var dismissBtn = document.getElementById("intastellarReviewDismiss");
        var popupBackdrop = document.getElementById("intastellarReviewPopupBackdrop");
        var popupLink = document.getElementById("intastellarReviewPopupLink");
        var popupClose = document.getElementById("intastellarReviewPopupClose");

        if (!banner || typeof intastellarReview === "undefined") return;

        function openPopup() {
            if (popup) {
                popup.classList.add("is-open");
                popup.setAttribute("aria-hidden", "false");
            }
        }

        function closePopup() {
            if (popup) {
                popup.classList.remove("is-open");
                popup.setAttribute("aria-hidden", "true");
            }
        }

        function dismissBanner() {
            var xhr = new XMLHttpRequest();
            xhr.open("POST", intastellarReview.ajaxUrl, true);
            xhr.setRequestHeader("Content-Type", "application/x-www-form-urlencoded");
            xhr.onreadystatechange = function () {
                if (xhr.readyState === 4 && xhr.status === 200) {
                    try {
                        var res = JSON.parse(xhr.responseText);
                        if (res.success && banner) banner.style.display = "none";
                    } catch (e) {}
                }
            };
            xhr.send("action=intastellar_dismiss_review&nonce=" + encodeURIComponent(intastellarReview.nonce));
        }

        if (openBtn) openBtn.addEventListener("click", openPopup);
        if (popupBackdrop) popupBackdrop.addEventListener("click", closePopup);
        if (popupClose) popupClose.addEventListener("click", closePopup);
        if (dismissBtn) dismissBtn.addEventListener("click", function () { dismissBanner(); });
        if (popupLink) {
            popupLink.addEventListener("click", function () {
                closePopup();
                dismissBanner();
            });
        }
        if (directLink) {
            directLink.addEventListener("click", function () { dismissBanner(); });
        }
        document.addEventListener("keydown", function (e) {
            if (e.key === "Escape") closePopup();
        });
    })();

    /* Banner template picker: show options that belong to the selected template */
    (function () {
        var inputs = document.querySelectorAll('input[name="intastellarBannerStyle"]');
        var options = document.querySelectorAll("[data-intastellar-template-option]");
        if (!inputs.length || !options.length) return;

        function sync() {
            var checked = document.querySelector('input[name="intastellarBannerStyle"]:checked');
            var value = checked ? checked.value : "";
            options.forEach(function (option) {
                option.hidden = option.getAttribute("data-intastellar-template-option") !== value;
            });
        }

        inputs.forEach(function (input) {
            input.addEventListener("change", sync);
        });
        sync();
    })();

    /* Color pickers: keep the hex text field, the swatch and template previews in sync */
    (function () {
        var previewVars = {
            intastellarCookieBannerColor_id: "--intastellar-brand",
            intastellarNovaBackgroundColor_id: "--intastellar-nova-bg"
        };
        var templates = document.querySelector(".intastellar-templates");

        document.querySelectorAll("[data-intastellar-color-for]").forEach(function (hexField) {
            var swatch = document.getElementById(hexField.getAttribute("data-intastellar-color-for"));
            if (!swatch) return;

            function apply(val) {
                var cssVar = previewVars[swatch.id];
                if (templates && cssVar) templates.style.setProperty(cssVar, val);
            }

            swatch.addEventListener("input", function () {
                hexField.value = swatch.value;
                apply(swatch.value);
            });
            hexField.addEventListener("input", function (e) {
                var val = e.target.value.trim();
                if (/^#?[0-9a-fA-F]{6}$/.test(val)) {
                    if (val.indexOf("#") !== 0) val = "#" + val;
                    swatch.value = val;
                    apply(val);
                }
            });
        });
    })();

    /* Privacy policy URL: soft warning when the link doesn't look like a policy page */
    (function () {
        var field = document.getElementById("intastellarPrivacyLink_id");
        var hint = document.getElementById("intastellarPrivacyLinkHint");
        if (!field || !hint) return;

        var policyKeywords = ["policy", "cookie", "privat", "privacy", "datenschutz", "handelsbetingelser"];

        function looksLikePolicyUrl(str) {
            var url;
            try {
                url = new URL(str);
            } catch (e) {
                return false;
            }
            var path = (url.pathname + url.search).toLowerCase();
            return policyKeywords.some(function (keyword) {
                return path.indexOf(keyword) !== -1;
            });
        }

        function check() {
            var invalid = field.value.trim() !== "" && !looksLikePolicyUrl(field.value.trim());
            field.classList.toggle("is-invalid", invalid);
            hint.hidden = !invalid;
        }

        field.addEventListener("input", check);
        check();
    })();

    /* Saving state: spinner on the clicked button, all submit buttons disabled to prevent double submits */
    (function () {
        var savingLabel = (window.intastellarAdmin && intastellarAdmin.saving) || "Saving…";

        function buttonsOf(form) {
            return form.querySelectorAll('button[type="submit"], input[type="submit"]');
        }

        document.querySelectorAll("form.intastellar-form").forEach(function (form) {
            form.addEventListener("submit", function (e) {
                if (form.classList.contains("is-saving")) {
                    e.preventDefault();
                    return;
                }
                var buttons = buttonsOf(form);
                var submitter = e.submitter || buttons[buttons.length - 1];

                // Disabled buttons are left out of the submitted data, so carry the clicked one's value.
                if (submitter && submitter.name) {
                    var carry = document.createElement("input");
                    carry.type = "hidden";
                    carry.name = submitter.name;
                    carry.value = submitter.value;
                    carry.setAttribute("data-intastellar-carry", "");
                    form.appendChild(carry);
                }

                form.classList.add("is-saving");
                form.setAttribute("aria-busy", "true");
                buttons.forEach(function (button) {
                    button.disabled = true;
                });
                if (submitter) {
                    submitter.setAttribute("data-intastellar-label", submitter.textContent);
                    submitter.classList.add("is-loading");
                    submitter.textContent = savingLabel;
                }
            });
        });

        // Restore buttons when the page comes back from the back/forward cache.
        window.addEventListener("pageshow", function (e) {
            if (!e.persisted) return;
            document.querySelectorAll("form.intastellar-form.is-saving").forEach(function (form) {
                form.classList.remove("is-saving");
                form.removeAttribute("aria-busy");
                form.querySelectorAll("[data-intastellar-carry]").forEach(function (input) {
                    input.remove();
                });
                buttonsOf(form).forEach(function (button) {
                    button.disabled = false;
                    if (button.hasAttribute("data-intastellar-label")) {
                        button.textContent = button.getAttribute("data-intastellar-label");
                        button.removeAttribute("data-intastellar-label");
                    }
                    button.classList.remove("is-loading");
                });
            });
        });
    })();

    /* A/B testing: live traffic split labels and confirmations for destructive actions */
    (function () {
        var range = document.getElementById("intastellar_ab_split");
        var outA = document.getElementById("intastellarABSplitA");
        var outB = document.getElementById("intastellarABSplitB");
        if (range && outA && outB) {
            range.addEventListener("input", function () {
                outB.textContent = range.value;
                outA.textContent = 100 - parseInt(range.value, 10);
            });
        }

        document.querySelectorAll("[data-intastellar-confirm]").forEach(function (button) {
            button.addEventListener("click", function (e) {
                if (!window.confirm(button.getAttribute("data-intastellar-confirm"))) {
                    e.preventDefault();
                }
            });
        });
    })();

    /* Cookie table shortcode copy button */
    (function () {
        var button = document.getElementById("icsShortcodeCopy");
        var field = document.getElementById("icsShortcodeField");
        if (!button || !field) return;

        var label = button.textContent;
        button.addEventListener("click", function () {
            field.select();
            if (navigator.clipboard) {
                navigator.clipboard.writeText(field.value);
            } else {
                document.execCommand("copy");
            }
            button.textContent = button.getAttribute("data-copied-label") || label;
            setTimeout(function () { button.textContent = label; }, 2000);
        });
    })();
});
