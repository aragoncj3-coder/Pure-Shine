// Pure Shine accounts: login, sign up, Google, mobile codes, forgot password.
// Load this file on every page with: <script src="auth.js"></script>
(function () {
    "use strict";

    var API = "api/auth.php";

    function $(id) { return document.getElementById(id); }

    // Make the "hidden" attribute always win, even if style.css sets display on the same element
    (function () {
        var st = document.createElement("style");
        st.textContent = "[hidden]{display:none !important}";
        document.head.appendChild(st);
    })();

    function call(action, data) {
        return fetch(API, {
            method: "POST",
            headers: { "Content-Type": "application/json" },
            body: JSON.stringify(Object.assign({ action: action }, data || {}))
        })
        .then(function (r) { return r.text(); })
        .then(function (text) {
            try { return JSON.parse(text); }
            catch (e) {
                return { ok: false, error: "The shop server sent an unexpected answer. Make sure the newest api/config.php, api/helpers.php and api/auth.php are in your api folder, and that you imported auth.sql in phpMyAdmin." };
            }
        })
        .catch(function () {
            return { ok: false, error: "Cannot reach the shop server. Start Apache and MySQL in XAMPP and open this page from http://localhost/." };
        });
    }

    // Show an error or success line (kind: "error" or "ok")
    function say(el, text, kind) {
        if (!el) return;
        el.textContent = text || "";
        el.classList.toggle("error", !!text && kind !== "ok");
        el.classList.toggle("ok", !!text && kind === "ok");
    }

    function busy(btn, on, text) {
        if (!btn) return;
        if (on) { btn.dataset.label = btn.textContent; btn.textContent = text || "Please wait..."; btn.disabled = true; }
        else { btn.textContent = btn.dataset.label || btn.textContent; btn.disabled = false; }
    }

    function onSubmit(form, fn) {
        if (!form) return;
        form.addEventListener("submit", function (e) { e.preventDefault(); fn(form); });
    }

    // Where to go after logging in or signing up: the home page.
    // (Only the My Account page asks for a different place, with ?next=Account.html)
    function nextUrl() {
        var m = /[?&]next=([^&]+)/.exec(location.search);
        var n = m ? decodeURIComponent(m[1]) : "";
        return /^Account\.html$/i.test(n) ? "Account.html" : "index.html";
    }

    function validEmail(s) { return /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(s); }

    // Demo mode: no SMS or email is sent yet, so show the code on screen
    function showDemoCode(box, code) {
        if (!box) return;
        box.textContent = "";
        if (!code) { box.hidden = true; return; }
        box.appendChild(document.createTextNode("Demo mode: no text message or email is sent yet. Your code is "));
        var s = document.createElement("strong");
        s.textContent = code;
        box.appendChild(s);
        box.hidden = false;
    }

    function countdown(btn, seconds) {
        var left = seconds;
        btn.disabled = true;
        btn.textContent = "Send a new code in " + left + "s";
        var timer = setInterval(function () {
            left--;
            if (left <= 0) { clearInterval(timer); btn.disabled = false; btn.textContent = "Send a new code"; }
            else { btn.textContent = "Send a new code in " + left + "s"; }
        }, 1000);
    }

    /* ---------- show / hide password ---------- */
    document.addEventListener("click", function (e) {
        if (!e.target.classList.contains("toggle-pw")) return;
        var input = e.target.previousElementSibling;
        var show = input.type === "password";
        input.type = show ? "text" : "password";
        e.target.textContent = show ? "Hide" : "Show";
        e.target.setAttribute("aria-label", show ? "Hide password" : "Show password");
    });

    /* ---------- header link: "Login", or the customer's username ---------- */
    function setupNav(user) {
        var link = $("auth-link");
        if (link) {
            if (user) {
                var first = user.name.split(" ")[0];

                link.textContent = "";
                link.classList.add("user-link");
                link.href = "Account.html";
                link.title = "My account: add your mobile number and delivery address";
                link.setAttribute("aria-label", "My account, " + user.name);

                var avatar = document.createElement("span");
                avatar.className = "avatar";
                avatar.setAttribute("aria-hidden", "true");
                avatar.textContent = first.charAt(0).toUpperCase();

                var nm = document.createElement("span");
                nm.className = "user-name";
                nm.textContent = first;

                link.appendChild(avatar);
                link.appendChild(nm);
            } else {
                link.href = "login.html";
            }
        }

        // Fill in the checkout form for a logged in customer
        if (user) {
            var n = $("cname"), p = $("cphone"), ad = $("caddress");
            if (n && !n.value) n.value = user.name;
            if (p && !p.value && user.phone) p.value = "0" + user.phone.replace("+63", "");
            if (ad && !ad.value && user.address) ad.value = user.address;
            setupWelcome(user);
        }

        // Cart count on pages that do not set it themselves
        var cc = $("cart-count");
        if (cc && cc.textContent === "0") {
            try {
                var cart = JSON.parse(localStorage.getItem("pureShineCart")) || [];
                cc.textContent = cart.reduce(function (sum, c) { return sum + (c.qty || 0); }, 0);
            } catch (e) {}
        }
    }

    // Home page only: ask new customers to add their mobile number and delivery address
    function setupWelcome(user) {
        if (!$("home")) return;
        var missing = [];
        if (!user.phone) missing.push("mobile number");
        if (!user.address) missing.push("delivery address");
        if (!missing.length) return;
        try { if (sessionStorage.getItem("psWelcomeHidden")) return; } catch (e) {}

        var header = document.querySelector("header");
        if (!header) return;

        var bar = document.createElement("div");
        bar.className = "welcome-bar";
        bar.setAttribute("role", "status");

        var msg = document.createElement("span");
        msg.textContent = "Welcome, " + user.name.split(" ")[0] + "! Add your " + missing.join(" and ") + " so checkout is faster.";

        var go = document.createElement("a");
        go.href = "Account.html#" + (user.phone ? "addresses" : "profile");
        go.textContent = "Complete my profile";

        var close = document.createElement("button");
        close.type = "button";
        close.setAttribute("aria-label", "Dismiss this message");
        close.textContent = "\u00D7";
        close.addEventListener("click", function () {
            try { sessionStorage.setItem("psWelcomeHidden", "1"); } catch (e) {}
            bar.remove();
        });

        bar.appendChild(msg);
        bar.appendChild(go);
        bar.appendChild(close);
        header.insertAdjacentElement("afterend", bar);
    }

    /* ---------- Google ---------- */
    function setupGoogle(cfg) {
        var box = $("google-btn");
        if (!box) return;
        var msg = $("google-msg");

        function onCredential(resp) {
            call("google", { credential: resp.credential }).then(function (r) {
                if (r.ok) { location.href = nextUrl(); }
                else { say(msg, r.error || "Google sign in failed."); }
            });
        }

        if (!cfg || !cfg.google_client_id) {
            var b = document.createElement("button");
            b.type = "button";
            b.className = "google-fallback";
            b.textContent = "Continue with Google";
            b.addEventListener("click", function () {
                say(msg, "Google sign in is not set up yet. The shop owner needs to add a Google Client ID (the GOOGLE_CLIENT_ID setting).");
            });
            box.appendChild(b);
            return;
        }

        var s = document.createElement("script");
        s.src = "https://accounts.google.com/gsi/client";
        s.async = true;
        s.defer = true;
        s.onload = function () {
            google.accounts.id.initialize({ client_id: cfg.google_client_id, callback: onCredential });
            google.accounts.id.renderButton(box, {
                theme: "outline", size: "large", shape: "pill", text: "continue_with",
                width: Math.max(200, Math.min(box.clientWidth || 320, 400))
            });
        };
        s.onerror = function () { say(msg, "Could not load Google sign in. Check your internet connection."); };
        document.head.appendChild(s);
    }

    /* ---------- Login page ---------- */
    onSubmit($("login-form"), function (form) {
        var msg = $("login-msg"), btn = form.querySelector(".auth-btn");
        var id = $("identifier").value.trim(), pw = $("password").value;
        say(msg, "");
        if (!id || !pw) { say(msg, "Enter your email or mobile number and your password."); return; }
        busy(btn, true, "Logging in...");
        call("login", { identifier: id, password: pw }).then(function (r) {
            if (r.ok) { location.href = nextUrl(); }
            else { say(msg, r.error || "Could not log in."); busy(btn, false); }
        });
    });

    /* ---------- Sign up page: tabs ---------- */
    var tabs = document.querySelectorAll(".tabs button");
    tabs.forEach(function (t) {
        t.addEventListener("click", function () {
            var which = t.getAttribute("data-tab");
            tabs.forEach(function (x) {
                var on = x === t;
                x.classList.toggle("active", on);
                x.setAttribute("aria-selected", on ? "true" : "false");
            });
            $("panel-email").hidden = which !== "email";
            $("panel-phone").hidden = which !== "phone";
        });
    });

    /* ---------- Sign up with email ---------- */
    onSubmit($("signup-email-form"), function (form) {
        var msg = $("signup-email-msg"), btn = form.querySelector(".auth-btn");
        var name = $("s-name").value.trim(), email = $("s-email").value.trim();
        var pw = $("s-pw").value, pw2 = $("s-pw2").value;
        say(msg, "");
        if (!name) { say(msg, "Enter your name."); return; }
        if (!validEmail(email)) { say(msg, "Enter a valid email address."); return; }
        if (pw.length < 8) { say(msg, "Your password must be at least 8 characters."); return; }
        if (pw !== pw2) { say(msg, "The two passwords do not match."); return; }
        busy(btn, true, "Creating account...");
        call("signup", { name: name, email: email, password: pw }).then(function (r) {
            if (r.ok) { location.href = nextUrl(); }
            else { say(msg, r.error || "Could not create your account."); busy(btn, false); }
        });
    });

    /* ---------- Sign up with mobile number ---------- */
    var pendingPhone = null;

    function sendPhoneCode(btn, msg, done) {
        busy(btn, true, "Sending code...");
        call("phone_start", pendingPhone).then(function (r) {
            busy(btn, false);
            if (!r.ok) { say(msg, r.error || "Could not send a code."); return; }
            done(r);
        });
    }

    onSubmit($("signup-phone-form"), function (form) {
        var msg = $("signup-phone-msg"), btn = form.querySelector(".auth-btn");
        var name = $("p-name").value.trim(), phone = $("p-phone").value.trim();
        var pw = $("p-pw").value, pw2 = $("p-pw2").value;
        say(msg, "");
        if (!name) { say(msg, "Enter your name."); return; }
        if (!/^(\+?63|0)9\d{9}$/.test(phone.replace(/[\s()-]/g, ""))) { say(msg, "Enter a valid Philippine mobile number, like 0917 123 4567."); return; }
        if (pw.length < 8) { say(msg, "Your password must be at least 8 characters."); return; }
        if (pw !== pw2) { say(msg, "The two passwords do not match."); return; }

        pendingPhone = { name: name, phone: phone, password: pw };
        sendPhoneCode(btn, msg, function (r) {
            form.hidden = true;
            $("signup-code-form").hidden = false;
            $("code-sent-to").textContent = r.phone;
            showDemoCode($("demo-code-signup"), r.dev_code);
            countdown($("resend-signup"), 60);
            $("p-code").focus();
        });
    });

    onSubmit($("signup-code-form"), function (form) {
        var msg = $("signup-code-msg"), btn = form.querySelector(".auth-btn");
        var code = $("p-code").value.trim();
        say(msg, "");
        if (!/^\d{6}$/.test(code)) { say(msg, "Enter the 6-digit code."); return; }
        busy(btn, true, "Checking...");
        call("phone_verify", { code: code }).then(function (r) {
            if (r.ok) { location.href = nextUrl(); }
            else { say(msg, r.error || "That code did not work."); busy(btn, false); }
        });
    });

    if ($("resend-signup")) {
        $("resend-signup").addEventListener("click", function () {
            var msg = $("signup-code-msg");
            say(msg, "");
            sendPhoneCode(this, msg, function (r) {
                say(msg, "A new code was sent.", "ok");
                showDemoCode($("demo-code-signup"), r.dev_code);
                countdown($("resend-signup"), 60);
            });
        });
    }

    if ($("change-number")) {
        $("change-number").addEventListener("click", function () {
            $("signup-code-form").hidden = true;
            $("signup-phone-form").hidden = false;
        });
    }

    /* ---------- Forgot password ---------- */
    var resetId = "";

    onSubmit($("forgot-start-form"), function (form) {
        var msg = $("forgot-start-msg"), btn = form.querySelector(".auth-btn");
        var id = $("f-id").value.trim();
        say(msg, "");
        if (!id) { say(msg, "Enter your email or mobile number."); return; }
        resetId = id;
        busy(btn, true, "Sending code...");
        call("forgot_start", { identifier: id }).then(function (r) {
            busy(btn, false);
            if (!r.ok) { say(msg, r.error || "Could not send a code."); return; }
            form.hidden = true;
            $("forgot-reset-form").hidden = false;
            say($("forgot-info"), r.message, "ok");
            showDemoCode($("demo-code-reset"), r.dev_code);
            if (r.demo_note) { $("demo-code-reset").textContent = r.demo_note; $("demo-code-reset").hidden = false; }
            countdown($("resend-reset"), 60);
            $("f-code").focus();
        });
    });

    onSubmit($("forgot-reset-form"), function (form) {
        var msg = $("forgot-reset-msg"), btn = form.querySelector(".auth-btn");
        var code = $("f-code").value.trim(), pw = $("f-pw").value, pw2 = $("f-pw2").value;
        say(msg, "");
        if (!/^\d{6}$/.test(code)) { say(msg, "Enter the 6-digit code."); return; }
        if (pw.length < 8) { say(msg, "Your new password must be at least 8 characters."); return; }
        if (pw !== pw2) { say(msg, "The two passwords do not match."); return; }
        busy(btn, true, "Saving...");
        call("forgot_reset", { identifier: resetId, code: code, password: pw }).then(function (r) {
            if (r.ok) {
                form.hidden = true;
                $("forgot-done").hidden = false;
            } else {
                say(msg, r.error || "Could not reset your password.");
                busy(btn, false);
            }
        });
    });

    if ($("resend-reset")) {
        $("resend-reset").addEventListener("click", function () {
            var msg = $("forgot-reset-msg"), btn = this;
            say(msg, "");
            busy(btn, true, "Sending code...");
            call("forgot_start", { identifier: resetId }).then(function (r) {
                busy(btn, false);
                if (!r.ok) { say(msg, r.error || "Could not send a code."); return; }
                say(msg, "A new code was sent.", "ok");
                showDemoCode($("demo-code-reset"), r.dev_code);
                countdown(btn, 60);
            });
        });
    }

    /* ---------- start ---------- */
    var isAuthPage = !!($("login-form") || $("signup-email-form") || $("forgot-start-form"));
    var needConfig = !!$("google-btn");

    Promise.all([call("me"), needConfig ? call("config") : Promise.resolve(null)]).then(function (r) {
        var user = r[0] && r[0].user ? r[0].user : null;
        setupNav(user);
        if (isAuthPage && user) { location.href = nextUrl(); return; }
        setupGoogle(r[1]);
    });
})();
