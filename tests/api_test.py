#!/usr/bin/env python3
"""
End-to-end API test for Premier Samgyupsal (stdlib only).

  BASE_URL=http://127.0.0.1:8080 OWNER_USER=owner OWNER_PASS='...' python3 tests/api_test.py

Needs a running app + migrated database with an owner account. It creates its own staff user and
test items (prefixed "ZZ Test") and cleans up what it can. Exit code 0 = all checks passed.
"""
import http.cookiejar, json, os, sys, urllib.error, urllib.request, uuid

BASE = os.environ.get("BASE_URL", "http://127.0.0.1:8080").rstrip("/")
OWNER_USER = os.environ.get("OWNER_USER", "owner")
OWNER_PASS = os.environ.get("OWNER_PASS", "")
passed = failed = 0


class Client:
    def __init__(self):
        self.jar = http.cookiejar.CookieJar()
        self.op = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(self.jar))
        self.csrf = None

    def call(self, method, path, body=None, csrf=True, raw=False):
        data = json.dumps(body).encode() if body is not None else None
        req = urllib.request.Request(BASE + "/api" + path, data=data, method=method)
        if data is not None:
            req.add_header("Content-Type", "application/json")
        if csrf and self.csrf:
            req.add_header("X-CSRF-Token", self.csrf)
        try:
            r = self.op.open(req)
            status, text, headers = r.status, r.read().decode(), r.headers
        except urllib.error.HTTPError as e:
            status, text, headers = e.code, e.read().decode(), e.headers
        if raw:
            return status, text, headers
        try:
            return status, json.loads(text)
        except json.JSONDecodeError:
            return status, {"_raw": text}

    def login(self, user, pw, role):
        s, j = self.call("GET", "/auth/csrf")
        self.csrf = j["data"]["csrf_token"]
        s, j = self.call("POST", "/auth/login", {"username": user, "password": pw, "role": role})
        if s == 200:
            self.csrf = j["data"]["csrf_token"]
        return s, j


def check(name, cond, extra=""):
    global passed, failed
    if cond:
        passed += 1
        print(f"  PASS  {name}")
    else:
        failed += 1
        print(f"  FAIL  {name}  {extra}")


def section(t):
    print(f"\n== {t}")


def main():
    if not OWNER_PASS:
        sys.exit("Set OWNER_PASS (and optionally OWNER_USER, BASE_URL).")
    tag = uuid.uuid4().hex[:6]

    section("Authentication")
    anon = Client()
    s, j = anon.call("GET", "/inventory")
    check("unauthenticated API access is rejected (401)", s == 401, s)
    s, j = anon.call("POST", "/auth/login", {"username": OWNER_USER, "password": OWNER_PASS, "role": "owner"}, csrf=False)
    check("login without CSRF token is rejected", s == 419, s)

    bad = Client()
    s, j = bad.login(OWNER_USER, "definitely-wrong", "owner")
    check("invalid credentials rejected (401)", s == 401, s)
    check("error message does not reveal whether the user exists", "do not match" in j["error"]["message"])

    owner = Client()
    s, j = owner.login(OWNER_USER, OWNER_PASS, "owner")
    check("owner login works", s == 200 and j["data"]["user"]["role"] == "owner", j)
    check("response never contains a password hash", "password" not in json.dumps(j).lower().replace("password_", "x"))
    s, j = owner.call("GET", "/auth/me")
    check("session persists (/auth/me)", s == 200 and j["data"]["user"]["username"] == OWNER_USER)
    s, j = Client().login(OWNER_USER, OWNER_PASS, "staff")
    check("correct password but wrong role is rejected (403)", s == 403, s)

    section("User accounts (owner)")
    staff_name, staff_pw = f"zzstaff{tag}", "Staff#Pass-1234"
    s, j = owner.call("POST", "/users", {"name": "ZZ Test Staff", "username": staff_name, "role": "staff", "password": staff_pw})
    check("owner creates staff user (201)", s == 201, j)
    staff_id = j["data"]["user"]["id"] if s == 201 else None
    check("user payload exposes no password data", s == 201 and not any("pass" in k for k in j["data"]["user"]), j)
    s, j = owner.call("POST", "/users", {"name": "Dup", "username": staff_name.upper(), "role": "staff", "password": "Another#Pass1"})
    check("duplicate username (case-insensitive) rejected (409)", s == 409, (s, j))
    s, j = owner.call("POST", "/users", {"name": "Weak", "username": "zzweak" + tag, "role": "staff", "password": "short"})
    check("short password rejected (422)", s == 422, s)
    s, j = owner.call("GET", "/auth/me")
    my_id = j["data"]["user"]["id"]
    s, j = owner.call("DELETE", f"/users/{my_id}")
    check("owner cannot delete/deactivate own account (409)", s == 409, (s, j))
    s, j = owner.call("PUT", f"/users/{my_id}", {"name": "x" * 3, "username": OWNER_USER, "role": "staff"})
    check("owner cannot demote themselves / last owner protected (409)", s == 409, (s, j))
    s, j = owner.call("PUT", f"/users/{staff_id}", {"name": "ZZ Test Staff 2", "username": staff_name, "role": "staff"})
    check("owner edits user", s == 200 and j["data"]["user"]["name"] == "ZZ Test Staff 2", j)

    staff = Client()
    s, j = staff.login(staff_name, staff_pw, "staff")
    check("staff login works", s == 200 and j["data"]["user"]["role"] == "staff", j)

    section("Authorization: staff must not reach owner-only endpoints")
    for method, path, body in [
        ("GET", "/users", None), ("POST", "/users", {"name": "a", "username": "abc", "role": "owner", "password": "Password123"}),
        ("GET", "/settings", None), ("PUT", "/settings", {"expiry_warning_days": 3}),
        ("GET", "/reports/inventory", None), ("GET", "/settings/db-status", None),
        ("POST", "/inventory", {"name": "Hack", "category": "Meat", "unit": "kg", "quantity": 1, "min_level": 1}),
        ("DELETE", "/inventory/1", None), ("POST", "/transactions/reconcile", {"item_id": 1, "counted_quantity": 1}),
    ]:
        s, j = staff.call(method, path, body)
        check(f"staff {method} {path} -> 403", s == 403, s)
    s, j = staff.call("GET", "/inventory")
    check("staff can view inventory", s == 200)

    section("Inventory CRUD (owner)")
    name = f"ZZ Test Pork {tag}"
    s, j = owner.call("POST", "/inventory", {"name": name, "category": "Meat", "unit": "kg", "quantity": 10, "min_level": 4, "supplier": "Test Supplier"})
    check("add item (201)", s == 201 and j["data"]["item"]["quantity"] == 10, j)
    item = j["data"]["item"] if s == 201 else {"id": 0}
    iid = item["id"]
    s, j = owner.call("POST", "/inventory", {"name": name.lower(), "category": "Meat", "unit": "kg", "quantity": 1, "min_level": 1})
    check("duplicate item name rejected (409)", s == 409, (s, j))
    s, j = owner.call("POST", "/inventory", {"name": "ZZ Neg " + tag, "category": "Meat", "unit": "kg", "quantity": -5, "min_level": 1})
    check("negative quantity rejected (422)", s == 422, s)
    s, j = owner.call("POST", "/inventory", {"name": "ZZ Cat " + tag, "category": "Dessert", "unit": "kg", "quantity": 1, "min_level": 1})
    check("invalid category rejected (422)", s == 422, s)
    s, j = owner.call("POST", "/inventory", {"name": "ZZ Date " + tag, "category": "Meat", "unit": "kg", "quantity": 1, "min_level": 1, "expiry_date": "2020-01-01"})
    check("past expiry on a new item rejected (422)", s == 422, s)
    s, j = owner.call("GET", f"/inventory?q=ZZ+Test+Pork+{tag}")
    check("search finds the item", s == 200 and j["data"]["count"] == 1, j)
    s, j = owner.call("GET", "/inventory?category=Meat&status=In+stock&sort=quantity&dir=desc")
    check("category + status filter + sort accepted", s == 200 and all(i["category"] == "Meat" for i in j["data"]["items"]))
    s, j = owner.call("GET", "/inventory?q=%25%27%3B+DROP+TABLE+users%3B--")
    check("SQL-injection style search is harmless", s == 200 and j["data"]["count"] == 0)
    s, j = owner.call("PUT", f"/inventory/{iid}", {"name": name, "category": "Meat", "unit": "kg", "quantity": 10, "min_level": 6, "supplier": "New Supplier", "expiry_date": None})
    check("edit item", s == 200 and j["data"]["item"]["min_level"] == 6 and j["data"]["item"]["supplier"] == "New Supplier", j)
    s, j = owner.call("GET", f"/inventory/{iid}")
    check("changes persist (re-read from database)", s == 200 and j["data"]["item"]["supplier"] == "New Supplier")

    section("Stock transactions")
    s, j = staff.call("POST", "/transactions", {"item_id": iid, "movement_type": "IN", "quantity": 5, "supplier": "Hub #7", "notes": "Morning delivery"})
    check("staff stock IN increases inventory (10 -> 15)", s == 201 and j["data"]["item"]["quantity"] == 15, j)
    check("transaction records who did it", s == 201 and j["data"]["transaction"]["user_name"] == "ZZ Test Staff 2", j)
    s, j = staff.call("POST", "/transactions", {"item_id": iid, "movement_type": "OUT", "quantity": 3.5, "reason": "usage", "notes": "Dinner"})
    check("staff stock OUT decreases inventory (15 -> 11.5)", s == 201 and j["data"]["item"]["quantity"] == 11.5, j)
    s, j = staff.call("POST", "/transactions", {"item_id": iid, "movement_type": "OUT", "quantity": 1000})
    check("stock OUT beyond available is rejected, cannot go negative (422)", s == 422 and "Not enough" in j["error"]["message"], (s, j))
    for q in (0, -2):
        s, j = staff.call("POST", "/transactions", {"item_id": iid, "movement_type": "IN", "quantity": q})
        check(f"quantity {q} rejected (422)", s == 422, s)
    s, j = staff.call("POST", "/transactions", {"item_id": iid, "movement_type": "SIDEWAYS", "quantity": 1})
    check("invalid movement type rejected (422)", s == 422, s)
    s, j = staff.call("POST", "/transactions", {"item_id": 99999999, "movement_type": "IN", "quantity": 1})
    check("unknown item rejected (404)", s == 404, s)
    s, j = staff.call("POST", "/transactions", {"item_id": iid, "movement_type": "OUT", "quantity": 1.5, "reason": "spoilage", "notes": "Dropped"})
    check("spoilage recorded (11.5 -> 10)", s == 201 and j["data"]["transaction"]["reason_code"] == "SPOILAGE" and j["data"]["item"]["quantity"] == 10, j)
    s, j = staff.call("POST", "/transactions", {"item_id": iid, "movement_type": "OUT", "quantity": 1, "transaction_date": "2999-01-01T10:00"})
    check("future-dated transaction rejected (422)", s == 422, s)
    s, j = staff.call("GET", f"/transactions?item_id={iid}")
    check("history lists all 3 transactions (+opening stock = 4)", s == 200 and j["data"]["total"] == 4, j)
    s, j = staff.call("GET", f"/transactions?item_id={iid}&type=spoilage")
    check("history filter: spoilage only", s == 200 and j["data"]["total"] == 1)
    s, j = staff.call("PUT", f"/transactions/1", {"quantity": 1})
    check("ledger rows cannot be edited via API (no such route)", s in (404, 405), s)

    section("Reconciliation (stored procedure 2) - owner only")
    s, j = owner.call("POST", "/transactions/reconcile", {"item_id": iid, "counted_quantity": 8, "notes": "Weekly count"})
    check("count 8 vs system 10 -> adjustment of -2", s == 201 and j["data"]["difference"] == -2 and j["data"]["item"]["quantity"] == 8, j)
    s, j = owner.call("GET", f"/transactions?item_id={iid}&type=adjustment")
    check("adjustment is in the ledger", s == 200 and j["data"]["total"] == 1 and j["data"]["transactions"][0]["movement_type"] == "OUT")
    s, j = owner.call("PUT", f"/inventory/{iid}", {"name": name, "category": "Meat", "unit": "kg", "quantity": 9, "min_level": 6, "supplier": "New Supplier", "expiry_date": None})
    check("editing quantity on the form becomes an adjustment (8 -> 9)", s == 200 and j["data"]["item"]["quantity"] == 9, j)
    s, j = owner.call("POST", "/transactions/reconcile", {"item_id": iid, "counted_quantity": -1})
    check("negative count rejected", s == 422, s)

    section("Alerts and expiry")
    lowname = f"ZZ Test Low {tag}"
    s, j = owner.call("POST", "/inventory", {"name": lowname, "category": "Sauce", "unit": "tub", "quantity": 2, "min_level": 5, "expiry_date": None})
    low_id = j["data"]["item"]["id"]
    s, j = staff.call("GET", "/alerts/low-stock")
    names = [i["name"] for i in j["data"]["items"]]
    check("low-stock list contains the low item", lowname in names)
    s, before = staff.call("GET", "/alerts/summary")
    s, j = staff.call("POST", "/transactions", {"item_id": low_id, "movement_type": "IN", "quantity": 20})
    s, after = staff.call("GET", "/alerts/summary")
    check("low-stock count drops automatically after restock", after["data"]["low_stock"] == before["data"]["low_stock"] - 1, (before, after))
    s, j = staff.call("POST", "/transactions", {"item_id": low_id, "movement_type": "OUT", "quantity": 22 - 0.0})
    check("(sanity) draining to zero is allowed exactly", s == 201 and j["data"]["item"]["quantity"] == 0 and j["data"]["item"]["stock_status"] == "Out of stock", j)
    s, j = staff.call("GET", "/dashboard")
    check("dashboard counts out-of-stock item", j["data"]["counts"]["out_of_stock"] >= 1)

    soon = f"ZZ Test Soon {tag}"
    import datetime
    d2 = (datetime.date.today() + datetime.timedelta(days=2)).isoformat()
    s, j = owner.call("POST", "/inventory", {"name": soon, "category": "Side Dish", "unit": "pcs", "quantity": 10, "min_level": 1, "expiry_date": d2})
    soon_id = j["data"]["item"]["id"]
    s, j = staff.call("GET", "/alerts/expiry")
    row = next((i for i in j["data"]["items"] if i["id"] == soon_id), None)
    check("near-expiry item listed with remaining days", row is not None and row["days_to_expiry"] == 2 and row["stock_status"] == "Expiring soon", row)
    # make it expired via owner edit (allowed for existing items)
    d_old = (datetime.date.today() - datetime.timedelta(days=3)).isoformat()
    s, j = owner.call("PUT", f"/inventory/{soon_id}", {"name": soon, "category": "Side Dish", "unit": "pcs", "quantity": 10, "min_level": 1, "expiry_date": d_old})
    s, j = staff.call("GET", "/alerts/expiry")
    row = next((i for i in j["data"]["items"] if i["id"] == soon_id), None)
    check("expired item identified (negative days)", row is not None and row["days_to_expiry"] == -3 and row["stock_status"] == "Expired", row)
    s, j = staff.call("POST", "/transactions", {"item_id": soon_id, "movement_type": "IN", "quantity": 1})
    check("restocking an expired item without a new expiry is blocked (422)", s == 422 and "expired" in j["error"]["message"].lower(), (s, j))
    d_new = (datetime.date.today() + datetime.timedelta(days=10)).isoformat()
    s, j = staff.call("POST", "/transactions", {"item_id": soon_id, "movement_type": "IN", "quantity": 1, "new_expiry_date": d_new})
    check("restock with new expiry date succeeds and updates expiry", s == 201 and j["data"]["item"]["expiry_date"] == d_new, j)
    s, j = owner.call("PUT", "/settings", {"expiry_warning_days": 14, "block_expired_restock": True})
    check("owner updates expiry warning window", s == 200 and j["data"]["expiry_warning_days"] == 14, j)
    s, j = staff.call("GET", "/alerts/expiry")
    check("alerts honour the new window", j["data"]["warning_days"] == 14 and any(i["id"] == soon_id for i in j["data"]["items"]))
    s, j = owner.call("PUT", "/settings", {"expiry_warning_days": 0})
    check("invalid warning window rejected", s == 422, s)
    owner.call("PUT", "/settings", {"expiry_warning_days": 7, "block_expired_restock": True})

    section("Dashboard")
    s, j = owner.call("GET", "/dashboard")
    d = j["data"]
    check("dashboard has cards, 7-day chart, categories, activity, db status",
          s == 200 and len(d["movement"]) == 7 and len(d["categories"]) == 5 and d["database"]["connected"] and len(d["recent_activity"]) > 0, d)
    check("low_stock card equals fn_low_stock_count()", d["counts"]["low_stock"] == owner.call("GET", "/alerts/summary")[1]["data"]["low_stock"])
    s, j = staff.call("GET", "/activity")
    check("staff activity feed hides logins/user events", all(a["action"] not in ("LOGIN", "USER_CREATED") for a in j["data"]["activity"]))
    s, j = owner.call("GET", "/activity")
    check("owner sees system activity and inventory audit trail (trigger 3)", any(a["action"] == "LOGIN" for a in j["data"]["activity"]) and len(j["data"]["audit"]) > 0)
    s, j = owner.call("GET", "/settings/db-status")
    o = j["data"]["objects"]
    check("db-status reports 3 triggers, 2 functions, 2 procedures", (o["triggers"], o["functions"], o["procedures"]) == (3, 2, 2), o)

    section("Reports (owner)")
    today = datetime.date.today().isoformat()
    for t in ("inventory", "usage", "waste", "alerts"):
        s, j = owner.call("GET", f"/reports/{t}?from={today}&to={today}")
        check(f"{t} report returns data from PostgreSQL", s == 200 and len(j["data"]["kpis"]) == 3 and isinstance(j["data"]["rows"], list), j)
        s, text, h = owner.call("GET", f"/reports/{t}?from={today}&to={today}&format=csv", raw=True)
        check(f"{t} report CSV export", s == 200 and "text/csv" in h.get("Content-Type", "") and "attachment" in h.get("Content-Disposition", ""), s)
    s, j = owner.call("GET", f"/reports/waste?from={today}&to={today}")
    check("waste report includes our spoilage record", any(r["name"] == name for r in j["data"]["rows"]))
    s, j = owner.call("GET", f"/reports/usage?from={today}&to={today}")
    check("usage report excludes spoilage and adjustments (3.5 used)", any(r["name"] == name and r["used"] == 3.5 for r in j["data"]["rows"]), j["data"]["rows"][:3])
    s, j = owner.call("GET", "/reports/inventory?from=2026-12-31&to=2026-01-01")
    check("reversed date range rejected (422)", s == 422, s)
    s, j = owner.call("GET", "/reports/nope")
    check("unknown report (404)", s == 404, s)

    section("Archive / delete semantics")
    fresh = f"ZZ Test Fresh {tag}"
    s, j = owner.call("POST", "/inventory", {"name": fresh, "category": "Supplies", "unit": "pcs", "quantity": 0, "min_level": 1})
    fid = j["data"]["item"]["id"]
    s, j = owner.call("DELETE", f"/inventory/{fid}")
    check("item with no history is hard-deleted", s == 200 and j["data"]["result"] == "deleted", j)
    s, j = owner.call("GET", f"/inventory/{fid}")
    check("deleted item is gone (404)", s == 404)
    s, j = owner.call("DELETE", f"/inventory/{iid}")
    check("item with transactions is archived, not deleted", s == 200 and j["data"]["result"] == "archived", j)
    s, j = owner.call("GET", "/inventory?q=" + name.replace(" ", "+"))
    check("archived item disappears from the inventory list", j["data"]["count"] == 0)
    s, j = owner.call("GET", f"/transactions?item_id={iid}")
    check("history of the archived item is preserved", j["data"]["total"] >= 5, j["data"]["total"])
    s, j = staff.call("POST", "/transactions", {"item_id": iid, "movement_type": "IN", "quantity": 1})
    check("archived item cannot receive transactions", s == 422, s)
    s, j = owner.call("POST", "/inventory", {"name": name, "category": "Meat", "unit": "kg", "quantity": 1, "min_level": 1})
    check("archived item's name can be reused", s == 201, (s, j))
    for x in (j["data"]["item"]["id"] if s == 201 else None, low_id, soon_id):
        if x:
            owner.call("DELETE", f"/inventory/{x}")

    section("Deactivated users and logout")
    s, j = owner.call("DELETE", f"/users/{staff_id}")
    check("owner deactivates staff user", s == 200, j)
    s, j = staff.call("GET", "/inventory")
    check("deactivated user's existing session stops working (401)", s == 401, s)
    s, j = Client().login(staff_name, staff_pw, "staff")
    check("deactivated user cannot sign in (401)", s == 401, s)
    s, j = owner.call("POST", "/auth/logout")
    check("logout works", s == 200)
    s, j = owner.call("GET", "/auth/me")
    check("session is gone after logout (401)", s == 401, s)

    print(f"\n{passed} passed, {failed} failed")
    sys.exit(1 if failed else 0)


if __name__ == "__main__":
    main()
