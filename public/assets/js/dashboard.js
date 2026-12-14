/* Dashboard application. Every view loads its data from the PHP/PostgreSQL API; nothing is stored in the browser. */
(function () {
  "use strict";
  const body = document.body;
  const ME = { name: body.dataset.name, username: body.dataset.username, role: body.dataset.role };
  const OWNER = ME.role === "owner";
  PS.setCsrf(body.dataset.csrf);

  const e = PS.escapeHtml;
  const root = document.getElementById("view-container");
  const modalRoot = document.getElementById("modal-root");
  const toastRoot = document.getElementById("toast-region");
  const CATEGORIES = ["Meat", "Side Dish", "Sauce", "Supplies", "Beverage"];
  const STATUSES = ["In stock", "Low stock", "Out of stock", "Expiring soon", "Expired"];
  const OWNER_VIEWS = ["reports", "users", "settings"];
  const VIEWS = ["overview", "inventory", "transactions", "alerts", "expiry", ...OWNER_VIEWS];
  const TITLES = { overview: "Overview", inventory: "Stock management", transactions: "Stock in / stock out", alerts: "Low-stock alerts", expiry: "Expiry monitoring", reports: "Reports", users: "User accounts", settings: "Settings" };

  let activeView = "overview";
  let renderToken = 0;
  let modalOpen = false;
  const inv = { q: "", category: "", status: "", sort: "name", dir: "asc" };
  const hist = { type: "", item_id: "", from: "", to: "", page: 1 };
  const rep = { type: "inventory", from: "", to: "", data: null };

  // ---------------------------------------------------------------- helpers
  const num = (v) => Number(v || 0).toLocaleString(undefined, { maximumFractionDigits: 3 });
  const qty = (v, unit) => `${num(v)} ${e(unit || "")}`.trim();
  const dateText = (d) => d ? new Date(`${String(d).slice(0, 10)}T00:00:00`).toLocaleDateString(undefined, { month: "short", day: "numeric", year: "numeric" }) : "—";
  const dateTime = (d) => d ? new Date(d).toLocaleString(undefined, { month: "short", day: "numeric", year: "numeric", hour: "numeric", minute: "2-digit" }) : "—";
  const statusClass = (s) => `status-${String(s).toLowerCase().replace(/\s+/g, "-")}`;
  const badge = (s) => `<span class="status-badge ${statusClass(s)}">${e(s)}</span>`;
  const todayKey = () => { const d = new Date(); return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, "0")}-${String(d.getDate()).padStart(2, "0")}`; };
  const nowLocalInput = () => { const d = new Date(); d.setMinutes(d.getMinutes() - d.getTimezoneOffset()); return d.toISOString().slice(0, 16); };
  const debounce = (fn, ms) => { let t; return (...a) => { clearTimeout(t); t = setTimeout(() => fn(...a), ms); }; };
  const capital = (s) => s ? s.charAt(0).toUpperCase() + s.slice(1) : "";

  function toast(message, type) {
    const item = document.createElement("div");
    item.className = `toast ${type || "success"}`;
    item.textContent = message;
    toastRoot.appendChild(item);
    window.setTimeout(() => item.remove(), 4200);
  }

  function handleError(error, fallbackToast) {
    if (error.status === 401) { location.href = "/?expired=1"; return; }
    if (fallbackToast !== false) toast(error.message, "error");
  }

  function heading(title, subtitle, actions) {
    return `<div class="page-heading"><div><h1>${title}</h1><p>${subtitle}</p></div><div class="heading-actions">${actions || ""}</div></div>`;
  }

  function setView(html) {
    root.innerHTML = html;
    document.getElementById("page-breadcrumb").textContent = TITLES[activeView];
    document.title = `${TITLES[activeView]} | Premier Samgyupsal`;
    document.querySelectorAll(".nav-item").forEach((b) => b.classList.toggle("active", b.dataset.view === activeView));
    document.getElementById("sidebar").classList.remove("open");
    document.getElementById("mobile-menu").setAttribute("aria-expanded", "false");
    bindCommon();
  }

  function loadingView() { root.innerHTML = '<div class="loading" role="status">Loading…</div>'; }
  function errorView(error) {
    if (error.status === 401) { handleError(error); return; }
    root.innerHTML = `<div class="load-error" role="alert"><b>Could not load this page.</b><p>${e(error.message)}</p><button class="button button-primary button-small" data-retry>Try again</button></div>`;
    root.querySelector("[data-retry]").addEventListener("click", () => render());
  }

  // ---------------------------------------------------------------- modal
  function modal(title, subtitle, bodyHtml, submitLabel, onSubmit, danger) {
    modalOpen = true;
    modalRoot.innerHTML = `<div class="modal-root-backdrop"><section class="app-modal" role="dialog" aria-modal="true" aria-labelledby="modal-title"><h2 id="modal-title">${title}</h2><p>${subtitle}</p><form id="app-modal-form" novalidate>${bodyHtml}<p class="modal-error" role="alert" id="modal-error"></p><div class="modal-actions"><button type="button" class="button button-secondary button-small" data-modal-cancel>Cancel</button><button class="button ${danger ? "danger-button" : "button-primary"} button-small" type="submit">${submitLabel}</button></div></form></section></div>`;
    const backdrop = modalRoot.querySelector(".modal-root-backdrop");
    const form = modalRoot.querySelector("form");
    const submit = form.querySelector('button[type="submit"]');
    const err = form.querySelector("#modal-error");
    backdrop.addEventListener("mousedown", (ev) => { if (ev.target === backdrop) closeModal(); });
    form.querySelector("[data-modal-cancel]").addEventListener("click", closeModal);
    form.addEventListener("submit", async (ev) => {
      ev.preventDefault();
      err.textContent = "";
      form.querySelectorAll(".field-error").forEach((n) => n.classList.remove("field-error"));
      submit.disabled = true;
      try { await onSubmit(new FormData(form), form); }
      catch (error) {
        if (error.status === 401) { handleError(error); return; }
        err.textContent = error.message;
        Object.keys(error.fields || {}).forEach((f) => { const n = form.elements[f]; if (n) n.classList.add("field-error"); });
      } finally { submit.disabled = false; }
    });
    const first = form.querySelector("input:not([type=hidden]),select,textarea");
    if (first) first.focus();
    document.addEventListener("keydown", escapeModal);
    return form;
  }
  function escapeModal(ev) { if (ev.key === "Escape") closeModal(); }
  function closeModal() { modalRoot.innerHTML = ""; modalOpen = false; document.removeEventListener("keydown", escapeModal); }

  function confirmModal(title, message, label, onConfirm) {
    modal(title, message, "", label, async () => { await onConfirm(); closeModal(); }, true);
  }

  // ---------------------------------------------------------------- navigation
  function navigate(view, silent) {
    if (!VIEWS.includes(view)) view = "overview";
    if (OWNER_VIEWS.includes(view) && !OWNER) { toast("This section is available to the owner only.", "error"); view = "overview"; }
    activeView = view;
    if (location.hash !== `#${view}`) history.replaceState(null, "", `#${view}`);
    render(silent);
  }

  function render(silent) {
    const token = ++renderToken;
    if (!silent) loadingView();
    const views = { overview: renderOverview, inventory: renderInventory, transactions: renderTransactions, alerts: renderAlerts, expiry: renderExpiry, reports: renderReports, users: renderUsers, settings: renderSettings };
    return views[activeView](token).catch((error) => { if (token === renderToken) errorView(error); });
  }
  const stale = (token) => token !== renderToken;

  async function refreshBadges() {
    try {
      const s = await PS.get("/alerts/summary");
      document.getElementById("alert-count").textContent = String(s.low_stock);
      const ex = s.near_expiry + s.expired;
      const exNode = document.getElementById("expiry-count");
      exNode.textContent = String(ex); exNode.hidden = ex === 0;
      return s;
    } catch (error) { if (error.status === 401) handleError(error); return null; }
  }

  // ---------------------------------------------------------------- overview
  async function renderOverview(token) {
    const d = await PS.get("/dashboard");
    if (stale(token)) return;
    const c = d.counts;
    const cards = [
      ["Total items", c.total, "Unique inventory items", "▦", ""],
      ["Low stock", c.low_stock, "At or below minimum", "⌁", "alert"],
      ["Out of stock", c.out_of_stock, "Need replenishment", "!", "danger"],
      ["Near expiry", c.near_expiry, `Within ${d.expiry_warning_days} days`, "◷", "alert"],
      ["Expired", c.expired, "Review and log spoilage", "×", "danger"],
    ].map((x) => `<article class="summary-card ${x[4]}"><div class="summary-top">${x[0]}<span class="summary-icon">${x[3]}</span></div><strong>${x[1]}</strong><small>${x[2]}</small></article>`).join("");

    const max = Math.max(1, ...d.movement.flatMap((m) => [m.in, m.out]));
    const chart = d.movement.map((m) => `<div class="chart-column" title="${e(m.label)}: ${num(m.in)} in, ${num(m.out)} out"><div class="chart-bars"><span style="height:${Math.max(3, m.in / max * 100)}%"></span><span style="height:${Math.max(3, m.out / max * 100)}%"></span></div><label>${e(m.label)}</label></div>`).join("");
    const totalCount = c.total || 1;
    const cats = d.categories.map((x) => `<div class="category-row"><span>${e(x.category)}</span><div class="category-track"><span style="width:${x.count ? Math.max(x.count / totalCount * 100, 4) : 0}%"></span></div><strong>${x.count}</strong></div>`).join("");
    const act = d.recent_activity.length ? d.recent_activity.map(activityRow).join("") : `<div class="empty-state"><span>◷</span><b>No recent activity yet</b><p>Stock changes will appear here.</p></div>`;
    const db = d.database;
    const actions = OWNER ? `<button class="button button-primary button-small" data-action="add-item">＋ Add item</button>` : `<button class="button button-primary button-small" data-action="transaction-modal">＋ Log stock</button>`;

    setView(`${heading(`Good ${greeting()}, ${e(ME.name.split(" ")[0])}`, "Here’s the stock picture for Premier Samgyupsal.", actions)}
      <div class="summary-grid">${cards}</div>
      <div class="dashboard-grid"><section class="panel"><div class="panel-heading"><div><h2>Stock movement</h2><p>Quantity logged in and out · last 7 days</p></div><button class="panel-link" data-view-link="transactions">View history →</button></div><div class="bar-chart" role="img" aria-label="Stock in and out over the last seven days">${chart}</div><div class="chart-legend"><span><i></i>Stock in</span><span><i></i>Stock out</span></div><p class="chart-note">Totals add quantities across units (kg, pcs, L…).</p></section>
      <section class="panel"><div class="panel-heading"><div><h2>Items by category</h2><p>Current inventory mix</p></div><button class="panel-link" data-view-link="inventory">View items →</button></div><div class="category-bars">${cats}</div></section></div>
      <div class="two-col-wide"><section class="panel"><div class="panel-heading"><div><h2>Recent activity</h2><p>Latest changes</p></div><button class="panel-link" data-view-link="transactions">All transactions →</button></div><div class="activity-list">${act}</div></section>
      <section class="panel"><div class="panel-heading"><div><h2>Quick actions</h2><p>Common tasks in one click</p></div></div><div class="quick-actions">
        <button class="button button-primary button-small" data-action="transaction-modal" data-type="IN">↙ Stock in</button>
        <button class="button button-secondary button-small" data-action="transaction-modal" data-type="OUT">↗ Stock out</button>
        <button class="button button-secondary button-small" data-action="transaction-modal" data-type="OUT" data-reason="spoilage">× Log spoilage</button>
        <button class="button button-secondary button-small" data-view-link="alerts">⌁ Low-stock alerts</button>
        <button class="button button-secondary button-small" data-view-link="expiry">◷ Expiry monitoring</button>
        ${OWNER ? `<button class="button button-secondary button-small" data-action="add-item">＋ Add item</button><button class="button button-secondary button-small" data-view-link="reports">▤ Reports</button>` : ""}
      </div><div class="db-line"><span>Database connection</span><span class="status-badge ${db.connected ? "status-in-stock" : "status-expired"}">${db.connected ? `Connected · ${e(db.engine)} · ${db.latency_ms} ms` : "Disconnected"}</span></div></section></div>`);
    refreshBadges();
  }

  function activityRow(a) {
    const sym = a.movement_type === "IN" ? "↙" : a.movement_type === "OUT" ? "↗" : "•";
    return `<div class="activity-row"><span class="activity-symbol">${sym}</span><div class="activity-copy"><b>${e(a.description)}</b><small>${e(a.user_name)} · ${dateTime(a.created_at)}</small></div></div>`;
  }
  function greeting() { const h = new Date().getHours(); return h < 12 ? "morning" : h < 18 ? "afternoon" : "evening"; }

  // ---------------------------------------------------------------- inventory
  async function renderInventory(token) {
    setView(`${heading("Stock management", "Manage your ingredients, side dishes, sauces, and supplies.", OWNER ? `<button class="button button-primary button-small" data-action="add-item">＋ Add item</button>` : `<button class="button button-primary button-small" data-action="transaction-modal">＋ Log stock</button>`)}
      <div class="toolbar"><div class="toolbar-left"><div class="search-field"><input class="control-small" id="item-search" placeholder="Search inventory..." aria-label="Search inventory" value="${e(inv.q)}"></div><select class="control-small" id="category-filter" aria-label="Filter by category"><option value="">All categories</option>${CATEGORIES.map((c) => `<option ${inv.category === c ? "selected" : ""}>${c}</option>`).join("")}</select><select class="control-small" id="status-filter" aria-label="Filter by status"><option value="">All statuses</option>${STATUSES.map((s) => `<option ${inv.status === s ? "selected" : ""}>${s}</option>`).join("")}</select></div><div class="toolbar-right"><span class="inline-note" id="item-count"></span></div></div>
      <div id="inventory-table"><div class="loading">Loading…</div></div>`);
    const reload = () => loadInventoryTable();
    document.getElementById("item-search").addEventListener("input", debounce((ev) => { inv.q = ev.target.value.trim(); reload(); }, 250));
    document.getElementById("category-filter").addEventListener("change", (ev) => { inv.category = ev.target.value; reload(); });
    document.getElementById("status-filter").addEventListener("change", (ev) => { inv.status = ev.target.value; reload(); });
    await loadInventoryTable(token);
  }

  async function loadInventoryTable(token) {
    const t = token || renderToken;
    const params = new URLSearchParams({ sort: inv.sort, dir: inv.dir });
    ["q", "category", "status"].forEach((k) => { if (inv[k]) params.set(k, inv[k]); });
    let data;
    try { data = await PS.get(`/inventory?${params}`); } catch (error) { if (!stale(t)) { document.getElementById("inventory-table").innerHTML = `<div class="load-error">${e(error.message)}</div>`; handleError(error, false); } return; }
    if (stale(t) || activeView !== "inventory") return;
    const items = data.items;
    document.getElementById("item-count").textContent = `${items.length} item${items.length === 1 ? "" : "s"}`;
    const cols = [["name", "Item"], ["category", "Category"], ["quantity", "On hand"], ["min_level", "Minimum"], ["supplier", "Supplier"], ["expiry_date", "Expiry"], ["status", "Status"]];
    const th = cols.map(([k, l]) => `<th aria-sort="${inv.sort === k ? (inv.dir === "asc" ? "ascending" : "descending") : "none"}"><button class="table-sort" data-sort="${k}">${l} ${inv.sort === k ? (inv.dir === "asc" ? "↑" : "↓") : "↕"}</button></th>`).join("") + "<th>Actions</th>";
    const rows = items.map((i) => `<tr><td>${e(i.name)}</td><td>${e(i.category)}</td><td>${qty(i.quantity, i.unit)}</td><td>${qty(i.min_level, i.unit)}</td><td>${e(i.supplier || "—")}</td><td>${dateText(i.expiry_date)}</td><td>${badge(i.stock_status)}</td><td><div class="row-actions"><button class="icon-button" title="Record stock movement for ${e(i.name)}" data-action="transaction-modal" data-id="${i.id}">↕</button>${OWNER ? `<button class="icon-button" title="Edit ${e(i.name)}" data-action="edit-item" data-id="${i.id}">✎</button><button class="icon-button" title="Delete or archive ${e(i.name)}" data-action="delete-item" data-id="${i.id}" data-name="${e(i.name)}">×</button>` : ""}</div></td></tr>`).join("");
    document.getElementById("inventory-table").innerHTML = items.length
      ? `<div class="table-wrap"><table class="data-table"><thead><tr>${th}</tr></thead><tbody>${rows}</tbody></table></div><div class="table-footer"><span>Showing ${items.length} inventory item${items.length === 1 ? "" : "s"}</span><span>Sorted by ${e(cols.find((c) => c[0] === inv.sort)[1])} ${inv.dir === "asc" ? "↑" : "↓"}</span></div>`
      : `<div class="panel empty-state"><span>▦</span><b>No inventory items found</b><p>Try a different search or filter${OWNER ? ", or add an item to get started" : ""}.</p>${OWNER ? `<button class="button button-primary button-small" data-action="add-item">＋ Add item</button>` : ""}</div>`;
    document.querySelectorAll("[data-sort]").forEach((b) => b.addEventListener("click", () => {
      const f = b.dataset.sort; inv.dir = inv.sort === f && inv.dir === "asc" ? "desc" : "asc"; inv.sort = f; loadInventoryTable();
    }));
    bindActionButtons(document.getElementById("inventory-table"));
  }

  function itemFields(item) {
    const x = item || {};
    return `<div class="form-grid"><div class="form-field full"><label for="f-name">Item name</label><input class="control-small" id="f-name" name="name" required maxlength="60" value="${e(x.name || "")}" placeholder="e.g. Pork Belly"></div>
      <div class="form-field"><label for="f-category">Category</label><select class="control-small" id="f-category" name="category" required>${CATEGORIES.map((c) => `<option ${x.category === c ? "selected" : ""}>${c}</option>`).join("")}</select></div>
      <div class="form-field"><label for="f-unit">Unit</label><input class="control-small" id="f-unit" name="unit" required maxlength="15" value="${e(x.unit || "")}" placeholder="kg, pcs, L"></div>
      <div class="form-field"><label for="f-qty">Quantity on hand</label><input class="control-small" id="f-qty" name="quantity" type="number" min="0" step="0.001" required value="${x.quantity ?? ""}"></div>
      <div class="form-field"><label for="f-min">Minimum stock level</label><input class="control-small" id="f-min" name="min_level" type="number" min="0" step="0.001" required value="${x.min_level ?? ""}"></div>
      <div class="form-field full"><label for="f-supplier">Supplier</label><input class="control-small" id="f-supplier" name="supplier" maxlength="80" value="${e(x.supplier || "")}" placeholder="Supplier name"></div>
      <div class="form-field full"><label for="f-expiry">Expiry date (optional)</label><input class="control-small" id="f-expiry" name="expiry_date" type="date" value="${e(x.expiry_date || "")}"></div></div>
      ${item ? `<p class="form-help">Changing “Quantity on hand” records a count adjustment in the stock ledger. Use Stock in / out for deliveries and usage.</p>` : `<p class="form-help">A starting quantity is recorded as opening stock.</p>`}`;
  }
  function itemPayload(fd) {
    return { name: fd.get("name"), category: fd.get("category"), unit: fd.get("unit"), quantity: fd.get("quantity"), min_level: fd.get("min_level"), supplier: fd.get("supplier"), expiry_date: fd.get("expiry_date") || null };
  }
  function showItemModal(item) {
    if (!OWNER) return;
    modal(item ? "Edit inventory item" : "Add inventory item", "Enter valid item details. Item names must be unique.", itemFields(item), item ? "Save changes" : "Add item", async (fd) => {
      if (item) { await PS.put(`/inventory/${item.id}`, itemPayload(fd)); toast("Inventory item updated."); }
      else { await PS.post("/inventory", itemPayload(fd)); toast("Inventory item added."); }
      closeModal(); refreshAfterChange();
    });
  }
  async function editItem(id) {
    try { const d = await PS.get(`/inventory/${id}`); showItemModal(d.item); } catch (error) { handleError(error); }
  }
  function deleteItem(id, name) {
    confirmModal("Delete inventory item?", `Remove ${e(name)}? Items with stock history are archived so every past transaction stays in the reports; items with no history are deleted.`, "Delete item", async () => {
      const r = await PS.del(`/inventory/${id}`);
      toast(r.result === "archived" ? "Item archived. Its history was kept." : "Inventory item deleted.");
      refreshAfterChange();
    });
  }

  function refreshAfterChange() { refreshBadges(); render(true); }

  // ---------------------------------------------------------------- stock in / out
  function txnFields(items, d) {
    d = d || {};
    const type = d.type || "IN";
    return `<div class="form-grid"><div class="form-field full"><label for="txn-item">Inventory item</label><select class="control-small" id="txn-item" name="item_id" required><option value="">Choose an item...</option>${items.map((i) => `<option value="${i.id}" ${String(i.id) === String(d.itemId) ? "selected" : ""}>${e(i.name)} · ${num(i.quantity)} ${e(i.unit)} on hand</option>`).join("")}</select></div>
      <div class="form-field"><label for="txn-type">Movement</label><select class="control-small" id="txn-type" name="movement_type"><option value="IN" ${type === "IN" ? "selected" : ""}>Stock in</option><option value="OUT" ${type === "OUT" ? "selected" : ""}>Stock out</option></select></div>
      <div class="form-field"><label for="txn-quantity">Quantity</label><input class="control-small" id="txn-quantity" name="quantity" type="number" step="0.001" min="0.001" required placeholder="e.g. 5"></div>
      <div class="form-field full" data-for="OUT"><label for="txn-reason">Reason</label><select class="control-small" id="txn-reason" name="reason"><option value="usage" ${d.reason !== "spoilage" ? "selected" : ""}>Kitchen usage</option><option value="spoilage" ${d.reason === "spoilage" ? "selected" : ""}>Spoilage / waste</option></select></div>
      <div class="form-field full" data-for="IN"><label for="txn-supplier">Supplier / delivery notes</label><input class="control-small" id="txn-supplier" name="supplier" maxlength="80" placeholder="e.g. Davao Meat Hub, invoice #123"></div>
      <div class="form-field full" data-for="IN"><label for="txn-expiry">New delivery expiry date</label><input class="control-small" id="txn-expiry" name="new_expiry_date" type="date" min="${todayKey()}"><p class="form-help" data-expiry-help>Optional. Required when the item is already expired.</p></div>
      <div class="form-field full"><label for="txn-date">Transaction date &amp; time</label><input class="control-small" id="txn-date" name="transaction_date" type="datetime-local" value="${nowLocalInput()}" max="${nowLocalInput()}"></div>
      <div class="form-field full"><label for="txn-note">Notes (optional)</label><input class="control-small" id="txn-note" name="notes" maxlength="500" placeholder="Delivery or kitchen usage"></div></div>
      <p class="form-help" data-hint></p>`;
  }

  function bindTxnForm(form, items) {
    const sel = (n) => form.elements[n];
    let dateTouched = false;
    sel("transaction_date").addEventListener("input", () => { dateTouched = true; });
    function sync() {
      const isIn = sel("movement_type").value === "IN";
      form.querySelectorAll("[data-for]").forEach((n) => { n.hidden = n.dataset.for !== (isIn ? "IN" : "OUT"); });
      const item = items.find((i) => String(i.id) === sel("item_id").value);
      const expired = item && item.stock_status === "Expired";
      sel("new_expiry_date").required = Boolean(isIn && expired);
      form.querySelector("[data-expiry-help]").textContent = expired ? "Required: this item is expired. Enter the new delivery's expiry date to restock it." : "Optional. Enter the new delivery's expiry date to update this item.";
      const spoil = !isIn && sel("reason").value === "spoilage";
      form.querySelector("[data-hint]").textContent = isIn ? "Stock in adds to the on-hand quantity." : spoil ? "Recorded as stock out and included in the Spoilage and Waste report." : "Stock out cannot exceed the current on-hand amount.";
    }
    ["movement_type", "item_id", "reason"].forEach((n) => sel(n).addEventListener("change", sync));
    sync();
    return () => ({
      item_id: Number(sel("item_id").value) || null, movement_type: sel("movement_type").value, quantity: sel("quantity").value,
      reason: sel("movement_type").value === "OUT" ? sel("reason").value : undefined,
      supplier: sel("movement_type").value === "IN" ? sel("supplier").value : undefined,
      new_expiry_date: sel("movement_type").value === "IN" && sel("new_expiry_date").value ? sel("new_expiry_date").value : undefined,
      notes: sel("notes").value, transaction_date: dateTouched ? sel("transaction_date").value : undefined,
    });
  }

  async function submitTxn(payload) {
    if (!payload.item_id) throw new PS.ApiError("Choose an inventory item first.", 422);
    const r = await PS.post("/transactions", payload);
    refreshBadges();
    return r;
  }
  const resultText = (r) => `${r.item.name} now has ${num(r.item.quantity)} ${r.item.unit} on hand.`;

  async function openTxnModal(opts) {
    let items;
    try { items = (await PS.get("/inventory?sort=name")).items; } catch (error) { handleError(error); return; }
    const spoil = opts.reason === "spoilage";
    let read;
    const form = modal(spoil ? "Log spoilage" : "Record stock movement", spoil ? "Spoiled or expired stock is deducted and added to the waste report." : "Quantities update automatically after saving.", txnFields(items, { itemId: opts.itemId, type: opts.type, reason: opts.reason }), spoil ? "Log spoilage" : "Save transaction", async () => {
      const r = await submitTxn(read());
      toast(resultText(r));
      closeModal(); render(true);
    }, spoil);
    read = bindTxnForm(form, items);
  }

  async function renderTransactions(token) {
    const [itemsData] = await Promise.all([PS.get("/inventory?sort=name")]);
    if (stale(token)) return;
    const items = itemsData.items;
    const side = OWNER
      ? `<section class="panel"><div class="panel-heading"><div><h2>Reconcile a physical count</h2><p>Fixes differences with an adjustment entry — history is never edited.</p></div></div>
        <form id="recon-form" novalidate><div class="form-grid"><div class="form-field full"><label for="rc-item">Inventory item</label><select class="control-small" id="rc-item" name="item_id" required><option value="">Choose an item...</option>${items.map((i) => `<option value="${i.id}">${e(i.name)} · system: ${num(i.quantity)} ${e(i.unit)}</option>`).join("")}</select></div><div class="form-field"><label for="rc-count">Counted quantity</label><input class="control-small" id="rc-count" name="counted_quantity" type="number" min="0" step="0.001" required></div><div class="form-field"><label for="rc-notes">Notes</label><input class="control-small" id="rc-notes" name="notes" maxlength="400" placeholder="e.g. Weekly count"></div></div><p class="form-error" id="rc-error" role="alert"></p><div class="form-actions"><button class="button button-secondary button-small" type="submit">Reconcile count</button></div><div class="form-result" id="rc-result" hidden></div></form></section>`
      : `<section class="panel"><div class="panel-heading"><div><h2>Transaction notes</h2><p>Every stock movement is kept in history.</p></div></div><div class="activity-list"><div class="activity-row"><span class="activity-symbol">↙</span><div class="activity-copy"><b>Stock in</b><small>Record supplier deliveries or replenishment.</small></div></div><div class="activity-row"><span class="activity-symbol">↗</span><div class="activity-copy"><b>Stock out</b><small>Record kitchen usage. Over-deduction is blocked.</small></div></div><div class="activity-row"><span class="activity-symbol">!</span><div class="activity-copy"><b>Spoilage</b><small>Choose “Spoilage / waste” as the reason to log waste.</small></div></div></div></section>`;

    setView(`${heading("Stock in / stock out", "Record deliveries and kitchen usage to keep your quantities current.")}
      <div class="two-column"><section class="panel form-panel"><div class="panel-heading"><div><h2>Log a stock movement</h2><p>Quantities update automatically after saving.</p></div></div><form id="transaction-form" novalidate>${txnFields(items)}<p class="form-error" id="txn-error" role="alert"></p><div class="form-actions"><button class="button button-primary button-small" type="submit">Save transaction</button></div><div class="form-result" id="txn-result" hidden></div></form></section>${side}</div>
      <section class="panel" style="margin-top:14px"><div class="panel-heading"><div><h2>Transaction history</h2><p>Review stock activity and filter by item, type or date.</p></div></div>
      <div class="toolbar"><div class="history-filters"><select class="control-small" id="h-type" aria-label="Type"><option value="">All types</option><option value="in">Stock in</option><option value="out">Stock out (usage)</option><option value="spoilage">Spoilage</option><option value="adjustment">Adjustments</option></select><select class="control-small" id="h-item" aria-label="Item"><option value="">All items</option>${items.map((i) => `<option value="${i.id}">${e(i.name)}</option>`).join("")}</select><input class="control-small" type="date" id="h-from" aria-label="From date"><input class="control-small" type="date" id="h-to" aria-label="To date"></div></div><div id="transactions-table"><div class="loading">Loading…</div></div></section>`);

    const form = document.getElementById("transaction-form");
    const read = bindTxnForm(form, items);
    form.addEventListener("submit", async (ev) => {
      ev.preventDefault();
      const errNode = document.getElementById("txn-error"), result = document.getElementById("txn-result"), btn = form.querySelector('button[type="submit"]');
      errNode.textContent = ""; result.hidden = true; btn.disabled = true;
      try {
        const r = await submitTxn(read());
        toast("Stock transaction saved.");
        result.hidden = false;
        result.innerHTML = `<span>✓</span><span>${e(resultText(r))}${r.item.quantity <= r.item.min_level ? " ⚠ At or below the minimum level." : ""}</span>`;
        form.elements.quantity.value = ""; form.elements.notes.value = ""; form.elements.supplier.value = ""; form.elements.new_expiry_date.value = "";
        const opt = form.elements.item_id.querySelector(`option[value="${r.item.id}"]`);
        if (opt) opt.textContent = `${r.item.name} · ${num(r.item.quantity)} ${r.item.unit} on hand`;
        const known = items.find((i) => i.id === r.item.id); if (known) Object.assign(known, r.item);
        loadHistory();
      } catch (error) { if (error.status === 401) handleError(error); else errNode.textContent = error.message; }
      finally { btn.disabled = false; }
    });
    if (OWNER) bindRecon(items);
    const hf = { type: "h-type", item_id: "h-item", from: "h-from", to: "h-to" };
    Object.entries(hf).forEach(([k, id]) => {
      const n = document.getElementById(id); n.value = hist[k]; n.addEventListener("change", () => { hist[k] = n.value; hist.page = 1; loadHistory(); });
    });
    await loadHistory(token);
  }

  function bindRecon(items) {
    const form = document.getElementById("recon-form");
    form.addEventListener("submit", async (ev) => {
      ev.preventDefault();
      const errNode = document.getElementById("rc-error"), result = document.getElementById("rc-result");
      errNode.textContent = ""; result.hidden = true;
      if (!form.elements.item_id.value) { errNode.textContent = "Choose an inventory item first."; return; }
      try {
        const r = await PS.post("/transactions/reconcile", { item_id: Number(form.elements.item_id.value), counted_quantity: form.elements.counted_quantity.value, notes: form.elements.notes.value });
        result.hidden = false;
        result.innerHTML = `<span>✓</span><span>${r.difference === 0 ? "Count matches the system." : `Adjustment of ${r.difference > 0 ? "+" : ""}${num(r.difference)} ${e(r.item.unit)} recorded.`} ${e(r.item.name)} now has ${num(r.item.quantity)} ${e(r.item.unit)}.</span>`;
        toast("Count reconciled.");
        form.reset(); refreshBadges(); render(true);
      } catch (error) { if (error.status === 401) handleError(error); else errNode.textContent = error.message; }
    });
  }

  async function loadHistory(token) {
    const t = token || renderToken;
    const p = new URLSearchParams({ page: hist.page, per_page: 15 });
    ["type", "item_id", "from", "to"].forEach((k) => { if (hist[k]) p.set(k, hist[k]); });
    let d;
    try { d = await PS.get(`/transactions?${p}`); } catch (error) { const n = document.getElementById("transactions-table"); if (n) n.innerHTML = `<div class="load-error">${e(error.message)}</div>`; handleError(error, false); return; }
    if (stale(t) || activeView !== "transactions") return;
    const kind = (x) => x.reason_code === "SPOILAGE" ? ["Spoilage", "status-expired"] : x.reason_code === "ADJUSTMENT" ? ["Adjustment", "status-info"] : x.movement_type === "IN" ? ["Stock in", "status-in-stock"] : ["Stock out", "status-low-stock"];
    const rows = d.transactions.map((x) => { const [l, c] = kind(x); return `<tr><td>${dateTime(x.transaction_date)}</td><td>${e(x.item_name)}</td><td><span class="status-badge ${c}">${l}</span></td><td class="${x.movement_type === "IN" ? "qty-in" : "qty-out"}">${x.movement_type === "IN" ? "+" : "−"}${num(x.quantity)} ${e(x.unit)}</td><td>${num(x.quantity_before)} → ${num(x.quantity_after)}</td><td>${e(x.supplier || "")}${x.supplier && x.notes ? " · " : ""}${e(x.notes || (x.supplier ? "" : "—"))}</td><td>${e(x.user_name)}</td></tr>`; }).join("");
    document.getElementById("transactions-table").innerHTML = d.transactions.length
      ? `<div class="table-wrap"><table class="data-table"><thead><tr><th>Date &amp; time</th><th>Item</th><th>Type</th><th>Quantity</th><th>Balance</th><th>Notes</th><th>Recorded by</th></tr></thead><tbody>${rows}</tbody></table></div><div class="pager"><span>${d.total} transaction${d.total === 1 ? "" : "s"} · page ${d.page} of ${d.pages}</span><div class="pager-buttons"><button data-page="${d.page - 1}" ${d.page <= 1 ? "disabled" : ""}>← Previous</button><button data-page="${d.page + 1}" ${d.page >= d.pages ? "disabled" : ""}>Next →</button></div></div>`
      : `<div class="empty-state"><span>↕</span><b>No matching transactions</b><p>Stock movements will appear here.</p></div>`;
    document.querySelectorAll("#transactions-table [data-page]").forEach((b) => b.addEventListener("click", () => { hist.page = Number(b.dataset.page); loadHistory(); }));
  }

  // ---------------------------------------------------------------- alerts
  async function renderAlerts(token) {
    const d = await PS.get("/alerts/low-stock");
    if (stale(token)) return;
    const a = d.items;
    const body = a.length ? `<div class="alert-list">${a.map((i) => `<article class="alert-card ${i.quantity <= 0 ? "critical" : ""}"><span class="alert-icon">${i.quantity <= 0 ? "!" : "⌁"}</span><div class="alert-body"><b>${e(i.name)} ${badge(i.stock_status)}</b><small>${e(i.category)} · Minimum level ${qty(i.min_level, i.unit)} · Supplier: ${e(i.supplier || "not set")}</small></div><div class="alert-quantity">${qty(i.quantity, i.unit)}<small>on hand</small></div><button class="button button-secondary button-small" data-action="transaction-modal" data-type="IN" data-id="${i.id}">＋ Restock</button></article>`).join("")}</div>` : `<div class="panel empty-state"><span>✓</span><b>All clear — no low-stock items</b><p>Items at or below their minimum level will appear here.</p></div>`;
    setView(`${heading("Low-stock alerts", "Items at or below their minimum level, most urgent first.", `<span class="status-badge ${a.length ? "status-low-stock" : "status-in-stock"}">${a.length} alert${a.length === 1 ? "" : "s"}</span>`)}${body}`);
    document.getElementById("alert-count").textContent = String(a.length);
  }

  // ---------------------------------------------------------------- expiry
  async function renderExpiry(token) {
    const d = await PS.get("/alerts/expiry");
    if (stale(token)) return;
    const items = d.items;
    const body = items.length ? `<div class="alert-list">${items.map((i) => { const dd = i.days_to_expiry; return `<article class="alert-card ${dd < 0 ? "critical" : "expiry"}"><span class="alert-icon">${dd < 0 ? "×" : "◷"}</span><div class="alert-body"><b>${e(i.name)} ${badge(dd < 0 ? "Expired" : "Expiring soon")}</b><small>${e(i.category)} · Expiry ${dateText(i.expiry_date)} · ${qty(i.quantity, i.unit)} available</small></div><div class="alert-quantity">${dd < 0 ? `${Math.abs(dd)} day${dd === -1 ? "" : "s"} overdue` : dd === 0 ? "Expires today" : `${dd} day${dd === 1 ? "" : "s"} left`}<small>${dateText(i.expiry_date)}</small></div><button class="button button-secondary button-small" data-action="transaction-modal" data-type="OUT" data-reason="spoilage" data-id="${i.id}">Log spoilage</button></article>`; }).join("")}</div>` : `<div class="panel empty-state"><span>◷</span><b>No items near expiry</b><p>Items expiring within ${d.warning_days} days will appear here.</p></div>`;
    setView(`${heading("Expiry monitoring", `Items expiring within ${d.warning_days} days, plus anything already expired.`, OWNER ? `<button class="button button-secondary button-small" data-view-link="settings">⚙ Warning settings</button>` : "")}${body}`);
  }

  // ---------------------------------------------------------------- reports
  const REPORTS = [["inventory", "Current inventory"], ["usage", "Stock usage"], ["waste", "Spoilage & waste"], ["alerts", "Low stock & expiry"]];
  async function renderReports(token) {
    setView(`${heading("Reports", "Live figures calculated by PostgreSQL.", `<button class="button button-secondary button-small" data-action="export-csv">↓ Export CSV</button><button class="button button-primary button-small" data-action="print">⎙ Print report</button>`)}
      <div class="report-tabs" role="tablist">${REPORTS.map(([k, l]) => `<button class="report-tab ${rep.type === k ? "active" : ""}" role="tab" data-report="${k}">${l}</button>`).join("")}</div>
      <section class="panel"><div class="report-tools"><div class="form-field"><label for="report-from">From</label><input class="control-small" type="date" id="report-from" value="${e(rep.from)}"></div><div class="form-field"><label for="report-to">To</label><input class="control-small" type="date" id="report-to" value="${e(rep.to)}"></div><button class="button button-primary button-small" id="apply-report">Apply dates</button><button class="button button-secondary button-small" id="clear-report">Clear</button></div><p class="form-error" id="report-error" role="alert"></p><div class="report-result" id="report-result"><div class="loading">Loading…</div></div></section>`);
    document.querySelectorAll("[data-report]").forEach((b) => b.addEventListener("click", () => { rep.type = b.dataset.report; renderReports(renderToken); }));
    document.getElementById("apply-report").addEventListener("click", () => { rep.from = document.getElementById("report-from").value; rep.to = document.getElementById("report-to").value; loadReport(); });
    document.getElementById("clear-report").addEventListener("click", () => { rep.from = rep.to = ""; document.getElementById("report-from").value = ""; document.getElementById("report-to").value = ""; loadReport(); });
    await loadReport(token);
  }
  function reportQuery(extra) {
    const p = new URLSearchParams(extra || {});
    if (rep.from) p.set("from", rep.from);
    if (rep.to) p.set("to", rep.to);
    const s = p.toString();
    return `/reports/${rep.type}${s ? `?${s}` : ""}`;
  }
  async function loadReport(token) {
    const t = token || renderToken, err = document.getElementById("report-error");
    err.textContent = "";
    if (rep.from && rep.to && rep.from > rep.to) { err.textContent = "The From date must be on or before the To date."; document.getElementById("report-result").innerHTML = ""; return; }
    let r;
    try { r = await PS.get(reportQuery()); } catch (error) { err.textContent = error.message; document.getElementById("report-result").innerHTML = ""; handleError(error, false); return; }
    if (stale(t) || activeView !== "reports") return;
    rep.data = r;
    const cols = r.columns.filter((c) => !c.csv_only);
    const cell = (c, row) => {
      const v = row[c.key];
      if (v === null || v === undefined || v === "") return "—";
      if (c.type === "qty") return `${num(v)} ${e(row[c.unit] || "")}`;
      if (c.type === "date") return dateText(v);
      if (c.type === "datetime") return dateTime(v);
      if (c.type === "number") return num(v);
      if (c.type === "status") return badge(v);
      return e(v);
    };
    const range = r.type === "alerts" ? "Snapshot as of today" : `${r.from ? dateText(r.from) : "Beginning"} – ${r.to ? dateText(r.to) : "Today"}`;
    document.getElementById("report-result").innerHTML = `<div class="print-header"><h2>Premier Samgyupsal · ${e(r.title)}</h2><p>${e(range)} · Generated ${dateTime(r.generated_at)} by ${e(ME.name)}</p></div><p class="report-note">${e(r.note)}</p>
      <div class="report-kpis">${r.kpis.map((k) => `<div class="report-kpi"><small>${e(k.label)}</small><b>${e(typeof k.value === "number" ? num(k.value) : k.value)}</b></div>`).join("")}</div>
      ${r.rows.length ? `<div class="table-wrap"><table class="data-table"><thead><tr>${cols.map((c) => `<th>${e(c.label)}</th>`).join("")}</tr></thead><tbody>${r.rows.map((row) => `<tr>${cols.map((c) => `<td>${cell(c, row)}</td>`).join("")}</tr>`).join("")}</tbody></table></div><div class="table-footer"><span>${r.rows.length} row${r.rows.length === 1 ? "" : "s"}</span></div>` : `<div class="empty-state"><span>▤</span><b>No data for this report</b><p>Try a different date range.</p></div>`}`;
  }
  function exportCsv() {
    if (rep.from && rep.to && rep.from > rep.to) { toast("The From date must be on or before the To date.", "error"); return; }
    window.location.href = "/api" + reportQuery({ format: "csv" });
    toast("CSV export started.");
  }
  function printReport() {
    body.classList.add("printing-report");
    window.print();
  }
  window.addEventListener("afterprint", () => body.classList.remove("printing-report"));

  // ---------------------------------------------------------------- users
  async function renderUsers(token) {
    const d = await PS.get("/users");
    if (stale(token)) return;
    const rows = d.users.map((u) => `<div class="user-row"><span class="user-avatar">${e(u.name.charAt(0).toUpperCase())}</span><div><b>${e(u.name)}</b><small>@${e(u.username)} · ${u.last_login_at ? `last sign-in ${dateTime(u.last_login_at)}` : "never signed in"}</small></div><span class="user-role-chip">${capital(u.role)}</span>${u.is_active ? "" : `<span class="status-badge status-inactive">Inactive</span>`}${u.username === ME.username ? `<span class="inline-note">You</span>` : `<button class="icon-button" title="Edit ${e(u.username)}" data-action="edit-user" data-id="${u.id}">✎</button>${u.is_active ? `<button class="icon-button" title="Deactivate ${e(u.username)}" data-action="delete-user" data-id="${u.id}" data-name="${e(u.username)}">×</button>` : ""}`}</div>`).join("");
    setView(`${heading("User accounts", "Create and manage Owner and Staff access.", `<button class="button button-primary button-small" data-action="add-user">＋ Add user</button>`)}<section class="panel"><div class="panel-heading"><div><h2>Team access</h2><p>${d.users.filter((u) => u.is_active).length} active account${d.users.filter((u) => u.is_active).length === 1 ? "" : "s"}. Passwords are stored as secure hashes and never shown.</p></div></div><div class="user-list">${rows}</div></section><section class="panel" style="margin-top:14px"><div class="panel-heading"><div><h2>Role permissions</h2><p>Access is enforced on the server by role.</p></div></div><div class="two-column"><div class="activity-row"><span class="user-role-chip">Owner</span><div class="activity-copy"><b>Full access</b><small>Inventory, stock movements, count reconciliation, alerts, reports, users, settings, system activity.</small></div></div><div class="activity-row"><span class="user-role-chip">Staff</span><div class="activity-copy"><b>Kitchen access</b><small>View inventory, record stock in/out and spoilage, view alerts and expiry dates.</small></div></div></div></section>`);
  }
  function userFields(u) {
    const x = u || {};
    return `<div class="form-grid"><div class="form-field full"><label for="u-name">Full name</label><input class="control-small" id="u-name" name="name" required maxlength="80" value="${e(x.name || "")}"></div><div class="form-field"><label for="u-username">Username</label><input class="control-small" id="u-username" name="username" required minlength="3" maxlength="30" autocomplete="off" value="${e(x.username || "")}"></div><div class="form-field"><label for="u-role">Role</label><select class="control-small" id="u-role" name="role"><option value="staff" ${x.role === "staff" ? "selected" : ""}>Staff</option><option value="owner" ${x.role === "owner" ? "selected" : ""}>Owner</option></select></div><div class="form-field full"><label for="u-pass">${u ? "New password (leave blank to keep the current one)" : "Password (at least 8 characters)"}</label><input class="control-small" id="u-pass" name="password" type="password" ${u ? "" : "required"} minlength="8" maxlength="72" autocomplete="new-password"></div></div>${u ? `<label class="checkbox-field"><input type="checkbox" name="is_active" ${x.is_active ? "checked" : ""}><span>Account is active<small>Inactive users cannot sign in. Their history is kept.</small></span></label>` : ""}`;
  }
  function userModal(u) {
    modal(u ? "Edit user" : "Add team member", u ? "Update details, role or status." : "Create an Owner or Staff account.", userFields(u), u ? "Save changes" : "Create account", async (fd) => {
      const payload = { name: fd.get("name"), username: fd.get("username"), role: fd.get("role"), password: fd.get("password") || undefined };
      if (u) { payload.is_active = fd.get("is_active") === "on"; await PS.put(`/users/${u.id}`, payload); toast("User account updated."); }
      else { await PS.post("/users", payload); toast("User account created."); }
      closeModal(); render(true);
    });
  }
  async function editUser(id) { try { userModal((await PS.get(`/users/${id}`)).user); } catch (error) { handleError(error); } }
  function deleteUser(id, name) {
    confirmModal("Deactivate user account?", `“${e(name)}” will no longer be able to sign in. Their past transactions stay in the history.`, "Deactivate user", async () => {
      await PS.del(`/users/${id}`); toast("User account deactivated."); render(true);
    });
  }

  // ---------------------------------------------------------------- settings
  async function renderSettings(token) {
    const [s, db, act] = await Promise.all([PS.get("/settings"), PS.get("/settings/db-status"), PS.get("/activity?limit=40")]);
    if (stale(token)) return;
    const o = db.objects;
    const mig = db.migrations.map((m) => `<li>${e(m.version)} <span class="muted">· ${dateTime(m.applied_at)}</span></li>`).join("");
    const actRows = act.activity.map(activityRow).join("") || `<div class="empty-state"><b>No activity yet</b></div>`;
    const auditRows = act.audit.map((a) => `<div class="activity-row"><span class="activity-symbol">${a.operation === "INSERT" ? "＋" : a.operation === "DELETE" ? "×" : "✎"}</span><div class="activity-copy"><b>${e(a.operation)} · ${e(a.item_name || "item")}</b><small>${e(a.user_name)} · ${dateTime(a.changed_at)}</small>${a.changes.length ? `<div class="audit-change">${a.changes.map((c) => `${e(c.field)}: ${e(c.old ?? "—")} → ${e(c.new ?? "—")}`).join(" · ")}</div>` : ""}</div></div>`).join("") || `<div class="empty-state"><b>No audit records yet</b></div>`;
    setView(`${heading("Settings", "Configure expiry alerts and inventory preferences.")}
      <section class="panel"><div class="panel-heading"><div><h2>Database status</h2><p>Connection to the shared PostgreSQL database.</p></div><span class="status-badge ${db.connected ? "status-in-stock" : "status-expired"}">${db.connected ? `Online · PostgreSQL` : "Offline"}</span></div>
        <dl class="kv"><dt>Server version</dt><dd>PostgreSQL ${e(db.version)}</dd><dt>Database</dt><dd>${e(db.database)}</dd><dt>Response time</dt><dd>${db.latency_ms} ms</dd><dt>Time zone</dt><dd>${e(db.timezone)}</dd></dl>
        <p class="form-help">Database objects in use:</p><div class="object-pills"><span class="object-pill"><b>${o.triggers}</b>triggers</span><span class="object-pill"><b>${o.functions}</b>functions</span><span class="object-pill"><b>${o.procedures}</b>stored procedures</span></div>
        <details style="margin-top:12px"><summary class="form-help" style="cursor:pointer">Applied migrations (${db.migrations.length})</summary><ul class="form-help">${mig}</ul></details></section>
      <section class="panel" style="margin-top:14px"><div class="panel-heading"><div><h2>Inventory preferences</h2><p>Shared with the inventory, alert and expiry views.</p></div></div><form id="settings-form" novalidate><div class="settings-row"><div><label for="warning-days"><b>Expiry warning window</b></label><small>Flag items expiring within this many days (1–365).</small></div><div class="settings-control"><input class="control-small" type="number" id="warning-days" min="1" max="365" step="1" value="${s.expiry_warning_days}" required></div></div>
        <label class="checkbox-field"><input type="checkbox" id="block-expired" ${s.block_expired_restock ? "checked" : ""}><span>Require a new expiry date when restocking an expired item<small>Prevents fresh stock from being mixed with an expired date.</small></span></label>
        <p class="form-error" id="settings-error" role="alert"></p><div class="form-actions"><button class="button button-primary button-small" type="submit">Save preferences</button></div></form></section>
      <section class="panel" style="margin-top:14px"><div class="panel-heading"><div><h2>System activity</h2><p>Monitor what is happening in the system.</p></div></div><div class="tab-row"><button class="active" data-tab="act">Activity log</button><button data-tab="aud">Inventory audit trail</button></div><div class="activity-list" id="tab-act">${actRows}</div><div class="activity-list" id="tab-aud" hidden>${auditRows}</div></section>`);
    document.getElementById("settings-form").addEventListener("submit", async (ev) => {
      ev.preventDefault();
      const err = document.getElementById("settings-error"); err.textContent = "";
      try {
        await PS.put("/settings", { expiry_warning_days: Number(document.getElementById("warning-days").value), block_expired_restock: document.getElementById("block-expired").checked });
        toast("Settings saved."); refreshBadges();
      } catch (error) { if (error.status === 401) handleError(error); else err.textContent = error.message; }
    });
    document.querySelectorAll("[data-tab]").forEach((b) => b.addEventListener("click", () => {
      document.querySelectorAll("[data-tab]").forEach((x) => x.classList.toggle("active", x === b));
      document.getElementById("tab-act").hidden = b.dataset.tab !== "act";
      document.getElementById("tab-aud").hidden = b.dataset.tab !== "aud";
    }));
  }

  // ---------------------------------------------------------------- account (all roles)
  function accountModal() {
    modal("My account", `Signed in as @${e(ME.username)} (${capital(ME.role)}).`,
      `<div class="form-grid"><div class="form-field full"><label for="a-name">Display name</label><input class="control-small" id="a-name" name="name" maxlength="80" value="${e(ME.name)}"></div><div class="form-field full"><label for="a-cur">Current password (only to change it)</label><input class="control-small" id="a-cur" name="current_password" type="password" autocomplete="current-password"></div><div class="form-field full"><label for="a-new">New password (at least 8 characters)</label><input class="control-small" id="a-new" name="new_password" type="password" minlength="8" maxlength="72" autocomplete="new-password"></div></div>`,
      "Save", async (fd) => {
        const payload = { name: fd.get("name") };
        if (fd.get("new_password") || fd.get("current_password")) { payload.current_password = fd.get("current_password"); payload.new_password = fd.get("new_password"); }
        const r = await PS.patch("/auth/account", payload);
        ME.name = r.user.name;
        document.getElementById("user-name").textContent = ME.name;
        document.getElementById("user-avatar").textContent = ME.name.charAt(0).toUpperCase();
        toast("Account updated."); closeModal();
      });
  }

  // ---------------------------------------------------------------- wiring
  function bindActionButtons(container) {
    (container || root).querySelectorAll("[data-action]").forEach((b) => {
      if (b.dataset.bound) return;
      b.dataset.bound = "1";
      b.addEventListener("click", () => handleAction(b.dataset.action, b.dataset));
    });
  }
  function handleAction(action, ds) {
    if (action === "add-item") showItemModal(null);
    else if (action === "edit-item") editItem(ds.id);
    else if (action === "delete-item") deleteItem(ds.id, ds.name);
    else if (action === "transaction-modal") openTxnModal({ itemId: ds.id, type: ds.type, reason: ds.reason });
    else if (action === "add-user") userModal(null);
    else if (action === "edit-user") editUser(ds.id);
    else if (action === "delete-user") deleteUser(ds.id, ds.name);
    else if (action === "export-csv") exportCsv();
    else if (action === "print") printReport();
  }
  function bindCommon() {
    bindActionButtons();
    root.querySelectorAll("[data-view-link]").forEach((b) => b.addEventListener("click", () => navigate(b.dataset.viewLink)));
  }

  document.getElementById("today-date").textContent = new Date().toLocaleDateString(undefined, { weekday: "short", month: "short", day: "numeric" });
  document.querySelectorAll(".nav-item").forEach((b) => b.addEventListener("click", () => navigate(b.dataset.view)));
  document.getElementById("account-button").addEventListener("click", accountModal);
  document.getElementById("mobile-menu").addEventListener("click", (ev) => {
    const open = document.getElementById("sidebar").classList.toggle("open");
    ev.currentTarget.setAttribute("aria-expanded", String(open));
  });
  document.getElementById("logout-button").addEventListener("click", async () => {
    try { await PS.post("/auth/logout"); } catch (error) { /* leave anyway */ }
    location.href = "/";
  });
  window.addEventListener("hashchange", () => { const v = location.hash.slice(1); if (v && v !== activeView) navigate(v); });

  // Keep alert badges and live views fresh when other users change stock.
  window.setInterval(() => {
    if (document.hidden || modalOpen) return;
    refreshBadges();
    const f = document.activeElement;
    const typing = f && root.contains(f) && f.matches("input,select,textarea");
    if (!typing && ["overview", "alerts", "expiry"].includes(activeView)) render(true);
  }, 30000);

  // Start
  const start = location.hash.slice(1);
  activeView = VIEWS.includes(start) && (OWNER || !OWNER_VIEWS.includes(start)) ? start : "overview";
  render().then(() => refreshBadges().then((s) => {
    if (s && (s.low_stock || s.near_expiry || s.expired) && !sessionStorage.getItem("premierAlertsShown")) {
      try { sessionStorage.setItem("premierAlertsShown", "1"); } catch (error) { /* ignore */ }
      toast(`${s.low_stock} low-stock · ${s.near_expiry + s.expired} expiry alert${s.near_expiry + s.expired === 1 ? "" : "s"}.`, "warning");
    }
  }));
})();
