/* Shared API client + helpers. All data comes from the PHP/PostgreSQL backend: no local data store. */
(function () {
  "use strict";

  class ApiError extends Error {
    constructor(message, status, code, fields) {
      super(message);
      this.status = status; this.code = code; this.fields = fields || {};
    }
  }

  let csrfToken = null;

  async function request(method, path, body, retried) {
    const headers = { Accept: "application/json" };
    if (body !== undefined) headers["Content-Type"] = "application/json";
    if (method !== "GET" && csrfToken) headers["X-CSRF-Token"] = csrfToken;
    let response;
    try {
      response = await fetch("/api" + path, {
        method, headers, credentials: "same-origin", cache: "no-store",
        body: body !== undefined ? JSON.stringify(body) : undefined,
      });
    } catch (error) {
      throw new ApiError("Cannot reach the server. Check your connection and try again.", 0, "network");
    }
    let json = null;
    try { json = await response.json(); } catch (error) { /* non-JSON error page */ }
    if (!response.ok || !json || json.ok === false) {
      if (response.status === 419 && !retried) {          // stale CSRF token: fetch a fresh one once
        await loadSession();
        return request(method, path, body, true);
      }
      const err = (json && json.error) || {};
      throw new ApiError(err.message || `The server returned an error (${response.status}).`, response.status, err.code, err.fields);
    }
    return json.data;
  }

  /** Starts/loads the session, stores the CSRF token and returns the signed-in user (or null). */
  async function loadSession() {
    const data = await request("GET", "/auth/csrf", undefined, true);
    csrfToken = data.csrf_token;
    return data.user;
  }

  const escapeHtml = (value) => String(value == null ? "" : value).replace(/[&<>"']/g,
    (c) => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c]));

  window.PS = {
    ApiError, escapeHtml, loadSession,
    setCsrf(token) { csrfToken = token; },
    get: (path) => request("GET", path),
    post: (path, body) => request("POST", path, body || {}),
    put: (path, body) => request("PUT", path, body || {}),
    patch: (path, body) => request("PATCH", path, body || {}),
    del: (path) => request("DELETE", path),
  };
})();
