/* Landing page: navigation + login modal that authenticates against the PostgreSQL-backed API. */
(function () {
  "use strict";
  const modal = document.getElementById("login-modal");
  const form = document.getElementById("login-form");
  const errorNode = document.getElementById("login-error");
  const usernameInput = document.getElementById("username");
  const passwordInput = document.getElementById("password");
  const roleInput = document.getElementById("login-role");
  const submit = document.getElementById("login-submit");
  const triggers = document.querySelectorAll(".login-trigger");
  let returnFocus = null;
  let signedIn = false;

  function openModal() {
    if (signedIn) { location.href = "/dashboard.php"; return; }
    returnFocus = document.activeElement;
    modal.classList.add("open");
    modal.setAttribute("aria-hidden", "false");
    window.setTimeout(() => roleInput.focus(), 50);
  }
  function closeModal() {
    modal.classList.remove("open");
    modal.setAttribute("aria-hidden", "true");
    errorNode.textContent = "";
    passwordInput.value = "";
    if (returnFocus) returnFocus.focus();
  }

  triggers.forEach((button) => button.addEventListener("click", openModal));
  document.querySelector(".modal-close").addEventListener("click", closeModal);
  modal.addEventListener("click", (event) => { if (event.target === modal) closeModal(); });
  document.addEventListener("keydown", (event) => {
    if (event.key === "Escape" && modal.classList.contains("open")) closeModal();
    // keep keyboard focus inside the dialog while it is open
    if (event.key === "Tab" && modal.classList.contains("open")) {
      const focusable = modal.querySelectorAll("button, input, select");
      const first = focusable[0], last = focusable[focusable.length - 1];
      if (event.shiftKey && document.activeElement === first) { event.preventDefault(); last.focus(); }
      else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first.focus(); }
    }
  });

  form.addEventListener("submit", async (event) => {
    event.preventDefault();
    const role = roleInput.value, username = usernameInput.value.trim(), password = passwordInput.value;
    if (!role) { errorNode.textContent = "Choose whether you are signing in as Owner or Staff."; roleInput.focus(); return; }
    if (!username || !password) { errorNode.textContent = "Enter both your username and password."; return; }
    errorNode.textContent = "";
    submit.disabled = true;
    try {
      const data = await PS.post("/auth/login", { role: role.toLowerCase(), username, password });
      PS.setCsrf(data.csrf_token);
      location.href = "/dashboard.php";
    } catch (error) {
      errorNode.textContent = error.message;
      passwordInput.value = "";
      if (error.status === 403) roleInput.focus(); else passwordInput.focus();
    } finally {
      submit.disabled = false;
    }
  });

  // Mobile navigation
  const menuToggle = document.querySelector(".menu-toggle"), nav = document.querySelector(".site-nav");
  menuToggle.addEventListener("click", () => {
    const open = nav.classList.toggle("open");
    menuToggle.setAttribute("aria-expanded", String(open));
  });
  nav.querySelectorAll("a").forEach((link) => link.addEventListener("click", () => {
    nav.classList.remove("open");
    menuToggle.setAttribute("aria-expanded", "false");
  }));

  // Prepare the session (CSRF token). If the visitor is already signed in, offer the dashboard directly.
  PS.loadSession().then((user) => {
    if (!user) return;
    signedIn = true;
    triggers.forEach((button) => { button.innerHTML = 'Open dashboard <span aria-hidden="true">→</span>'; });
  }).catch(() => { /* server unreachable: the login form will report the error when used */ });
})();
