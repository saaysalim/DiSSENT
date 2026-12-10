/*
 * Help assistant (plan phase 2, 10/12/2026): the "How can I help you?" box on help.php and
 * the "Need help?" panel on every other page. Both send the question to help_ask.php and
 * show the 1-3 best Help answers as links. Without JavaScript the box is a normal form
 * (POST to help.php) and "Need help?" is a link to help.php.
 * Texts come from data attributes on the box, so they can be translated.
 */
(function () {
    "use strict";

    function el(tag, className, text) {
        var node = document.createElement(tag);
        if (className) {
            node.className = className;
        }
        if (text !== undefined) {
            node.textContent = text;
        }
        return node;
    }

    function initialiseBox(box) {
        var form = box.querySelector("form[data-help-form]");
        var input = form ? form.querySelector('input[name="q"]') : null;
        var log = box.querySelector("[data-help-log]");
        var button = form ? form.querySelector('button[type="submit"]') : null;

        if (!form || !input || !log || form.dataset.helpReady === "true") {
            return;
        }
        form.dataset.helpReady = "true";

        function bubble(kind, text) {
            var item = el("li", "help-bubble help-bubble--" + kind);
            if (text !== undefined) {
                item.appendChild(el("p", null, text));
            }
            log.appendChild(item);
            log.hidden = false;
            return item;
        }

        function renderAnswer(item, data) {
            item.textContent = "";
            if (data.status === "ok" && data.items && data.items.length) {
                item.appendChild(el("p", null, box.dataset.msgFound));
                var list = el("ul", "help-answers");
                data.items.forEach(function (answer) {
                    var li = el("li");
                    var link = el("a", "help-answers__link", answer.q);
                    link.href = box.dataset.helpPage + "#" + encodeURIComponent(answer.id);
                    li.appendChild(link);
                    li.appendChild(el("p", "help-answers__excerpt", answer.excerpt));
                    list.appendChild(li);
                });
                item.appendChild(list);
                return;
            }
            var text = data.status === "limited" ? box.dataset.msgLimited
                : data.status === "invalid" ? box.dataset.msgInvalid
                : box.dataset.msgNone;
            item.appendChild(el("p", null, text));
            if (data.status === "none" || data.status === "error") {
                var contact = el("a", "help-answers__contact", box.dataset.msgContact);
                contact.href = box.dataset.contactPage;
                item.appendChild(contact);
            }
        }

        form.addEventListener("submit", function (event) {
            var question = input.value.trim();
            event.preventDefault();
            if (question === "") {
                input.focus();
                return;
            }

            bubble("question", question);
            var answer = bubble("answer", box.dataset.msgSearching);
            answer.setAttribute("aria-busy", "true");
            input.value = "";
            if (button) {
                button.disabled = true;
            }

            var body = new FormData();
            body.append("q", question);

            fetch(box.dataset.askUrl, { method: "POST", body: body, credentials: "same-origin", headers: { "Accept": "application/json" } })
                .then(function (response) { return response.json(); })
                .catch(function () { return { status: "error" }; })
                .then(function (data) {
                    renderAnswer(answer, data || { status: "error" });
                    answer.removeAttribute("aria-busy");
                    if (button) {
                        button.disabled = false;
                    }
                    answer.scrollIntoView({ block: "nearest" });
                });
        });
    }

    // "Need help?" opens the panel (on help.php it jumps to the box at the top instead).
    function initialiseLauncher() {
        var launcher = document.getElementById("helpLauncher");
        var panel = document.getElementById("helpPanel");
        if (!launcher || !panel) {
            return;
        }
        var close = panel.querySelector("[data-help-close]");
        var input = panel.querySelector('input[name="q"]');

        function setOpen(open) {
            panel.hidden = !open;
            launcher.setAttribute("aria-expanded", open ? "true" : "false");
            if (open && input) {
                input.focus();
            } else if (!open) {
                launcher.focus();
            }
        }

        launcher.addEventListener("click", function (event) {
            event.preventDefault();
            setOpen(panel.hidden);
        });
        if (close) {
            close.addEventListener("click", function () { setOpen(false); });
        }
        document.addEventListener("keydown", function (event) {
            if (event.key === "Escape" && !panel.hidden) {
                setOpen(false);
            }
        });
    }

    // help.php#<answer id>: open that answer and show it (links from the assistant).
    function openLinkedAnswer() {
        var id = decodeURIComponent((window.location.hash || "").slice(1));
        var target = id ? document.getElementById(id) : null;
        if (target && target.tagName === "DETAILS") {
            target.open = true;
            target.scrollIntoView({ block: "start" });
            var summary = target.querySelector("summary");
            if (summary) {
                summary.focus({ preventScroll: true });
            }
        }
    }

    function initialise() {
        Array.prototype.forEach.call(document.querySelectorAll("[data-help-box]"), initialiseBox);
        initialiseLauncher();
        openLinkedAnswer();
        window.addEventListener("hashchange", openLinkedAnswer);
    }

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", initialise);
    } else {
        initialise();
    }
})();
