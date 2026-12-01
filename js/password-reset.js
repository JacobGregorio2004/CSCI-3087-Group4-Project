"use strict";

// Separate from auth.js so existing login and signup remain unchanged.
function initializePasswordReset() {
    const form = document.getElementById("resetForm");
    const message = document.getElementById("resetMessage");
    const submit = form.querySelector("button[type=submit]");
    const action = form.dataset.action;
    const isReset = action === "reset_password";
    let token = "";
    let completed = false;

    if (isReset) {
        token = new URLSearchParams(window.location.hash.slice(1)).get("token") || "";
        // Keep the token in this page's memory only; remove it from the address bar/history.
        if (window.location.hash) {
            window.history.replaceState(null, "", window.location.pathname + window.location.search);
        }
        if (!/^[a-f0-9]{64}$/.test(token)) {
            message.textContent = "This reset link is invalid or missing. Request a new one.";
            form.hidden = true;
            return;
        }
    }

    form.addEventListener("submit", async event => {
        event.preventDefault();
        if (completed || submit.disabled) return;
        message.textContent = "";
        message.classList.remove("success");
        submit.disabled = true;
        try {
            let fields;
            if (isReset) {
                const password = document.getElementById("password").value;
                const confirmPassword = document.getElementById("confirmPassword").value;
                const length = new TextEncoder().encode(password).length;
                if (length < 8 || length > 72 || password.includes("\0")) {
                    throw new Error("Password must be between 8 and 72 bytes.");
                }
                if (password !== confirmPassword) {
                    throw new Error("Passwords do not match.");
                }
                fields = { token, password, confirmPassword };
            } else {
                fields = { email: document.getElementById("email").value.trim() };
            }
            const result = await MyPlannerAPI.authenticate(action, fields);
            message.textContent = result.message;
            message.classList.add("success");
            form.reset();
            if (isReset) {
                completed = true;
                token = "";
                form.hidden = true;
            }
        } catch (error) {
            message.textContent = error.message;
        } finally {
            submit.disabled = completed;
        }
    });
    submit.disabled = false;
}

initializePasswordReset();
