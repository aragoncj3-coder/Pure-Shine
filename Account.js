// Pure Shine "My Account" page. Needs auth.js and api/account.php
(function () {
    "use strict";

    var API = "api/account.php";
    var state = { user: null, addresses: [], ordersLoaded: false };
    var PANELS = ["profile", "addresses", "orders", "security"];

    function $(id) { return document.getElementById(id); }

    function h(tag, cls, text) {
        var e = document.createElement(tag);
        if (cls) e.className = cls;
        if (text != null) e.textContent = text;
        return e;
    }

    function call(action, data) {
        return fetch(API, {
            method: "POST",
            headers: { "Content-Type": "application/json" },
            body: JSON.stringify(Object.assign({ action: action }, data || {}))
        })
        .then(function (r) { return r.text(); })
        .then(function (text) {
            var r;
            try { r = JSON.parse(text); }
            catch (e) { return { ok: false, error: "The shop server sent an unexpected answer. Check that the api folder is uploaded and the database tables exist (api/schema.sql)." }; }
            if (r && r.login) { location.href = "login.html?next=Account.html"; }
            return r;
        })
        .catch(function () {
            return { ok: false, error: "Cannot reach the shop server. Start Apache and MySQL in XAMPP and open this page from http://localhost/." };
        });
    }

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
        form.addEventListener("submit", function (e) { e.preventDefault(); fn(form); });
    }

    function fmtPhone(p) {
        if (!p) return "";
        var local = "0" + String(p).replace("+63", "");
        return local.slice(0, 4) + " " + local.slice(4, 7) + " " + local.slice(7);
    }

    function fmtDate(s, withTime) {
        var d = new Date(String(s).replace(" ", "T"));
        if (isNaN(d)) return s;
        var opts = { year: "numeric", month: "long", day: "numeric" };
        if (withTime) { opts.hour = "numeric"; opts.minute = "2-digit"; }
        return d.toLocaleString("en-PH", opts);
    }

    function validEmail(s) { return /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(s); }
    function validPhone(s) { return /^(\+?63|0)9\d{9}$/.test(s.replace(/[\s()-]/g, "")); }

    /* ---------- menu and panels ---------- */
    function showPanel(name) {
        if (PANELS.indexOf(name) < 0) name = "profile";
        PANELS.forEach(function (p) { $("panel-" + p).hidden = (p !== name); });
        document.querySelectorAll(".acc-menu button[data-panel]").forEach(function (b) {
            var on = b.getAttribute("data-panel") === name;
            b.classList.toggle("active", on);
            if (on) b.setAttribute("aria-current", "page"); else b.removeAttribute("aria-current");
        });
        if (location.hash !== "#" + name) history.replaceState(null, "", "#" + name);
        if (name === "orders") loadOrders();
    }

    document.querySelectorAll(".acc-menu button[data-panel]").forEach(function (b) {
        b.addEventListener("click", function () { showPanel(b.getAttribute("data-panel")); });
    });
    window.addEventListener("hashchange", function () { showPanel(location.hash.slice(1)); });

    $("menu-Logout").addEventListener("click", function () {
        fetch("api/auth.php", {
            method: "POST",
            headers: { "Content-Type": "application/json" },
            body: JSON.stringify({ action: "logout" })
        }).then(function () { location.href = "index.html"; });
    });

    /* ---------- profile ---------- */
    function renderProfile() {
        var u = state.user;
        $("acc-hello").textContent = "Hi, " + u.name.split(" ")[0] + ". Manage your details, delivery addresses and orders here.";
        $("a-name").value = u.name;
        $("a-email").value = u.email || "";
        $("phone-text").textContent = u.phone ? fmtPhone(u.phone) : "Not added yet";
        $("phone-badge").hidden = !(u.phone && u.phone_verified);
        $("phone-change-btn").textContent = u.phone ? "Change mobile number" : "Add mobile number";
        $("since-text").textContent = fmtDate(u.since, false);

        var methods = [];
        if (u.has_password) methods.push("your password");
        if (u.has_google) methods.push("Google");
        $("methods-text").textContent = methods.join(" and ") || "-";

        $("pw-title").textContent = u.has_password ? "Change password" : "Set a password";
        $("pw-current-row").hidden = !u.has_password;
        $("del-pw-row").hidden = !u.has_password;
        $("email-pw-row").hidden = true;
    }

    $("a-email").addEventListener("input", function () {
        var changed = this.value.trim().toLowerCase() !== (state.user.email || "").toLowerCase();
        $("email-pw-row").hidden = !(changed && state.user.has_password);
    });

    onSubmit($("profile-form"), function (form) {
        var msg = $("profile-msg"), btn = form.querySelector(".auth-btn");
        var name = $("a-name").value.trim(), email = $("a-email").value.trim();
        say(msg, "");
        if (!name) { say(msg, "Enter your name."); return; }
        if (email && !validEmail(email)) { say(msg, "Enter a valid email address."); return; }
        busy(btn, true, "Saving...");
        call("profile_save", { name: name, email: email, password: $("a-email-pw").value }).then(function (r) {
            busy(btn, false);
            if (!r.ok) { say(msg, r.error || "Could not save your changes."); return; }
            state.user.name = r.name;
            state.user.email = r.email;
            $("a-email-pw").value = "";
            renderProfile();
            say(msg, "Your changes were saved.", "ok");
        });
    });

    /* ---------- mobile number ---------- */
    function closePhoneEdit() {
        $("phone-edit").hidden = true;
        $("phone-view").hidden = false;
        $("phone-start-form").hidden = false;
        $("phone-code-form").hidden = true;
        $("a-phone").value = "";
        $("a-phone-code").value = "";
        say($("phone-start-msg"), "");
        say($("phone-code-msg"), "");
    }

    $("phone-change-btn").addEventListener("click", function () {
        $("phone-view").hidden = true;
        $("phone-edit").hidden = false;
        $("a-phone").focus();
    });
    document.querySelectorAll('[data-cancel="phone"]').forEach(function (b) { b.addEventListener("click", closePhoneEdit); });

    onSubmit($("phone-start-form"), function (form) {
        var msg = $("phone-start-msg"), btn = form.querySelector(".auth-btn");
        var phone = $("a-phone").value.trim();
        say(msg, "");
        if (!validPhone(phone)) { say(msg, "Enter a valid Philippine mobile number, like 0917 123 4567."); return; }
        busy(btn, true, "Sending code...");
        call("phone_change_start", { phone: phone }).then(function (r) {
            busy(btn, false);
            if (!r.ok) { say(msg, r.error || "Could not send a code."); return; }
            form.hidden = true;
            $("phone-code-form").hidden = false;
            $("phone-sent-to").textContent = fmtPhone(r.phone);
            var box = $("demo-code-phone");
            box.textContent = "";
            if (r.dev_code) {
                box.appendChild(document.createTextNode("Demo mode: no text message is sent yet. Your code is "));
                box.appendChild(h("strong", "", r.dev_code));
                box.hidden = false;
            } else { box.hidden = true; }
            $("a-phone-code").focus();
        });
    });

    onSubmit($("phone-code-form"), function (form) {
        var msg = $("phone-code-msg"), btn = form.querySelector(".auth-btn");
        var code = $("a-phone-code").value.trim();
        say(msg, "");
        if (!/^\d{6}$/.test(code)) { say(msg, "Enter the 6-digit code."); return; }
        busy(btn, true, "Checking...");
        call("phone_change_verify", { code: code }).then(function (r) {
            busy(btn, false);
            if (!r.ok) { say(msg, r.error || "That code did not work."); return; }
            state.user.phone = r.phone;
            state.user.phone_verified = true;
            closePhoneEdit();
            renderProfile();
        });
    });

    /* ---------- addresses ---------- */
    function renderAddresses() {
        var list = $("addr-list");
        list.textContent = "";
        if (!state.addresses.length) {
            list.appendChild(h("p", "", "You have no saved addresses yet. Add one to check out faster."));
            return;
        }
        state.addresses.forEach(function (a) {
            var card = h("div", "addr-card" + (a.is_default ? " default" : ""));

            var top = h("div", "addr-top");
            top.appendChild(h("span", "badge", a.label));
            if (a.is_default) top.appendChild(h("span", "badge solid", "Default"));
            card.appendChild(top);

            card.appendChild(h("p", "addr-name", a.recipient + "  |  " + fmtPhone(a.phone)));
            var line = [a.line1, "Brgy. " + a.barangay, a.city, a.province, a.postal].filter(Boolean).join(", ");
            card.appendChild(h("p", "", line));
            if (a.notes) card.appendChild(h("p", "hint", "Note: " + a.notes));
            if (a.lat != null && a.lng != null) {
                var link = h("a", "", "View map pin");
                link.href = "https://www.google.com/maps?q=" + a.lat + "," + a.lng;
                link.target = "_blank";
                link.rel = "noopener";
                var p = h("p", "hint");
                p.appendChild(link);
                card.appendChild(p);
            }

            var actions = h("div", "addr-actions");
            var edit = h("button", "link-btn", "Edit");
            edit.type = "button";
            edit.addEventListener("click", function () { openAddrForm(a); });
            actions.appendChild(edit);

            if (!a.is_default) {
                var def = h("button", "link-btn", "Set as default");
                def.type = "button";
                def.addEventListener("click", function () {
                    call("address_default", { id: a.id }).then(function (r) {
                        if (r.ok) { state.addresses = r.addresses; renderAddresses(); }
                        else { say($("addr-msg"), r.error); }
                    });
                });
                actions.appendChild(def);
            }

            var del = h("button", "link-btn danger-link", "Delete");
            del.type = "button";
            del.addEventListener("click", function () {
                if (!confirm("Delete this address?")) return;
                call("address_delete", { id: a.id }).then(function (r) {
                    if (r.ok) { state.addresses = r.addresses; renderAddresses(); say($("addr-msg"), "Address deleted.", "ok"); }
                    else { say($("addr-msg"), r.error); }
                });
            });
            actions.appendChild(del);

            card.appendChild(actions);
            list.appendChild(card);
        });
    }

    function setPinStatus(text) { $("pin-status").textContent = text; }

    function openAddrForm(a) {
        var f = $("addr-form");
        say($("addr-form-msg"), "");
        say($("addr-msg"), "");
        $("addr-form-title").textContent = a ? "Edit address" : "New address";
        $("a-id").value = a ? a.id : "";
        $("a-label").value = a ? a.label : "Home";
        $("a-recipient").value = a ? a.recipient : (state.user ? state.user.name : "");
        $("a-rphone").value = a ? fmtPhone(a.phone) : (state.user && state.user.phone ? fmtPhone(state.user.phone) : "");
        $("a-line1").value = a ? a.line1 : "";
        $("a-barangay").value = a ? a.barangay : "";
        $("a-city").value = a ? a.city : "";
        $("a-province").value = a ? a.province : "";
        $("a-postal").value = a && a.postal ? a.postal : "";
        $("a-notes").value = a && a.notes ? a.notes : "";
        $("a-lat").value = a && a.lat != null ? a.lat : "";
        $("a-lng").value = a && a.lng != null ? a.lng : "";
        $("a-default").checked = a ? a.is_default : state.addresses.length === 0;
        setPinStatus(a && a.lat != null ? "A map pin is saved for this address." : "No map pin yet. This is optional and helps the rider find you.");
        f.hidden = false;
        f.scrollIntoView({ behavior: "smooth", block: "nearest" });
        $("a-recipient").focus();
    }

    $("addr-add").addEventListener("click", function () {
        if (state.addresses.length >= 5) { say($("addr-msg"), "You can save up to 5 addresses. Delete one to add another."); return; }
        openAddrForm(null);
    });
    $("addr-cancel").addEventListener("click", function () { $("addr-form").hidden = true; });

    $("pin-btn").addEventListener("click", function () {
        if (!navigator.geolocation) { setPinStatus("Your browser cannot share your location."); return; }
        setPinStatus("Finding your location...");
        navigator.geolocation.getCurrentPosition(function (pos) {
            $("a-lat").value = pos.coords.latitude.toFixed(6);
            $("a-lng").value = pos.coords.longitude.toFixed(6);
            setPinStatus("Map pin saved (accurate to about " + Math.round(pos.coords.accuracy) + " meters). Save the address to keep it.");
        }, function () {
            setPinStatus("Could not get your location. You can still save the address without it.");
        }, { enableHighAccuracy: true, timeout: 10000 });
    });

    onSubmit($("addr-form"), function (form) {
        var msg = $("addr-form-msg"), btn = form.querySelector(".auth-btn");
        say(msg, "");
        var data = {
            id: $("a-id").value,
            label: $("a-label").value,
            recipient: $("a-recipient").value.trim(),
            phone: $("a-rphone").value.trim(),
            line1: $("a-line1").value.trim(),
            barangay: $("a-barangay").value.trim(),
            city: $("a-city").value.trim(),
            province: $("a-province").value.trim(),
            postal: $("a-postal").value.trim(),
            notes: $("a-notes").value.trim(),
            lat: $("a-lat").value,
            lng: $("a-lng").value,
            is_default: $("a-default").checked
        };
        if (!data.recipient || !data.line1 || !data.barangay || !data.city || !data.province) {
            say(msg, "Please fill in the receiver's name, street, barangay, city and province."); return;
        }
        if (!validPhone(data.phone)) { say(msg, "Enter a valid Philippine mobile number, like 0917 123 4567."); return; }
        if (data.postal && !/^\d{4}$/.test(data.postal)) { say(msg, "The postal code should be 4 digits."); return; }

        busy(btn, true, "Saving...");
        call("address_save", data).then(function (r) {
            busy(btn, false);
            if (!r.ok) { say(msg, r.error || "Could not save the address."); return; }
            state.addresses = r.addresses;
            renderAddresses();
            form.hidden = true;
            say($("addr-msg"), "Address saved.", "ok");
        });
    });

    /* ---------- orders ---------- */
    function loadOrders() {
        if (state.ordersLoaded) return;
        var box = $("orders-list");
        call("orders").then(function (r) {
            box.textContent = "";
            if (!r.ok) { box.appendChild(h("p", "auth-msg error", r.error || "Could not load your orders.")); return; }
            state.ordersLoaded = true;
            if (!r.orders.length) {
                var p = h("p", "", "You have not placed an order yet. ");
                var a = h("a", "", "Start shopping");
                a.href = "Products.html";
                p.appendChild(a);
                box.appendChild(p);
                return;
            }
            r.orders.forEach(function (o) {
                var card = h("div", "order-card");
                var head = h("div", "order-head");
                head.appendChild(h("strong", "", "Order " + o.code));
                head.appendChild(h("span", "status" + (/waiting/i.test(o.status) ? " wait" : ""), o.status));
                card.appendChild(head);
                card.appendChild(h("p", "hint", fmtDate(o.date, true) + "  |  " + o.payment));

                var ul = h("ul", "order-items");
                o.items.forEach(function (it) {
                    ul.appendChild(h("li", "", it.qty + " x " + it.name + " (" + "\u20B1" + (it.price * it.qty).toFixed(2) + ")"));
                });
                card.appendChild(ul);
                card.appendChild(h("p", "order-total", "Total: \u20B1" + o.total.toFixed(2)));
                box.appendChild(card);
            });
        });
    }

    /* ---------- password ---------- */
    onSubmit($("password-form"), function (form) {
        var msg = $("password-msg"), btn = form.querySelector(".auth-btn");
        var cur = $("a-pw-current").value, pw = $("a-pw-new").value, pw2 = $("a-pw-new2").value;
        say(msg, "");
        if (state.user.has_password && !cur) { say(msg, "Enter your current password."); return; }
        if (pw.length < 8) { say(msg, "Your new password must be at least 8 characters."); return; }
        if (pw !== pw2) { say(msg, "The two new passwords do not match."); return; }
        busy(btn, true, "Saving...");
        call("password_save", { current: cur, password: pw }).then(function (r) {
            busy(btn, false);
            if (!r.ok) { say(msg, r.error || "Could not change your password."); return; }
            form.reset();
            state.user.has_password = true;
            renderProfile();
            say(msg, "Your password was updated.", "ok");
        });
    });

    /* ---------- delete account ---------- */
    onSubmit($("delete-form"), function (form) {
        var msg = $("delete-msg"), btn = form.querySelector(".auth-btn");
        say(msg, "");
        if ($("a-del-confirm").value.trim().toUpperCase() !== "DELETE") { say(msg, "Type DELETE to confirm."); return; }
        if (state.user.has_password && !$("a-del-pw").value) { say(msg, "Enter your password."); return; }
        if (!confirm("Delete your Pure Shine account for good?")) return;
        busy(btn, true, "Deleting...");
        call("delete_account", { password: $("a-del-pw").value, confirm: $("a-del-confirm").value }).then(function (r) {
            if (r.ok) { location.href = "index.html"; }
            else { say(msg, r.error || "Could not delete your account."); busy(btn, false); }
        });
    });

    /* ---------- start ---------- */
    call("load").then(function (r) {
        if (!r.ok) {
            $("acc-hello").textContent = r.error || "Could not load your account.";
            return;
        }
        state.user = r.user;
        state.addresses = r.addresses;
        renderProfile();
        renderAddresses();
        showPanel(location.hash.slice(1));
    });
})();