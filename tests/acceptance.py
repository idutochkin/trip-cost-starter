"""Проверки на временной базе. Запуск: python3 tests/acceptance.py [путь-к-php]."""

import concurrent.futures
import csv
import io
import json
import shutil
import socket
import sqlite3
import subprocess
import sys
import tempfile
import threading
import time
import urllib.error
import urllib.parse
import urllib.request
from contextlib import ExitStack
from pathlib import Path


ROOT = Path(__file__).resolve().parents[1]
PHP = sys.argv[1] if len(sys.argv) > 1 else "php"
PERIOD = "2026-10"
EXPECTED = {7: "62592.38", 8: "93924.18", 9: "29359.19",
            10: "59783.06", 11: "135041.71", 12: "73910.28"}


def start_server(stack, project):
    with socket.socket() as sock:
        sock.bind(("127.0.0.1", 0))
        port = sock.getsockname()[1]
    server = subprocess.Popen([PHP, "-S", f"127.0.0.1:{port}", "-t", "public"],
                              cwd=project, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    stack.callback(server.wait)
    stack.callback(server.terminate)
    for _ in range(100):
        try:
            with socket.create_connection(("127.0.0.1", port), timeout=0.1):
                return f"http://127.0.0.1:{port}"
        except OSError:
            time.sleep(0.025)
    raise RuntimeError("PHP server did not start")


def request(server, path, expected=200, form=None):
    opener = urllib.request.build_opener(urllib.request.ProxyHandler({}))
    data = None if form is None else urllib.parse.urlencode(form).encode()
    try:
        response = opener.open(server + path, data=data, timeout=8)
    except urllib.error.HTTPError as error:
        response = error
    with response:
        body = response.read()
        assert response.code == expected, (path, response.code, body)
        if response.headers.get_content_type() == "application/json":
            return json.loads(body)
        return body


def preview(server, period=PERIOD, expected=200):
    return request(server, "/api/billing_preview.php?period=" + period, expected)


def apply(server, version=None, expected=200, period=PERIOD):
    form = {"period": period}
    if version is not None:
        form["preview_version"] = version
    return request(server, "/api/billing_apply.php", expected, form)


def snapshot(db):
    return [db.execute(f"SELECT * FROM {table} ORDER BY id").fetchall()
            for table in ("invoices", "invoice_lines")]


def export(server):
    payload = request(server, "/export_1c.php")
    assert payload.startswith(b"\xef\xbb\xbf")
    rows = list(csv.reader(io.StringIO(payload.decode("utf-8-sig")), delimiter=";"))
    assert rows[0] == ["invoice", "inn", "client", "period", "trip", "amount"]
    return rows[1:]


def simultaneously(first, second):
    barrier = threading.Barrier(2)

    def run(callback):
        barrier.wait(timeout=5)
        return callback()

    with concurrent.futures.ThreadPoolExecutor(max_workers=2) as pool:
        a = pool.submit(run, first)
        b = pool.submit(run, second)
        return a.result(), b.result()


def verify_trip_split(server):
    def split(trip_id, code=200):
        return request(server, f"/api/trip_split.php?trip_id={trip_id}", code)

    api = split(11)
    assert api["cost"] == "48750.50"
    assert [(c["cargo_count"], c["volume_m3"], c["share"], c["amount"]) for c in api["clients"]] == [
        (2, 8, 0.8, "39000.40"), (1, 2, 0.2, "9750.10")
    ]
    assert [c["amount"] for c in split(6)["clients"]] == ["16666.66", "16666.67", "16666.67"]
    assert split(5)["notices"][0]["volume_m3"] == 2.389967
    assert all(notice["type"] == "estimated" for notice in split(8)["notices"])
    assert len(split(8)["notices"]) == 3
    assert any(n["cargo_id"] == 31 and n["volume_m3"] == 4 and n["type"] == "outlier"
               for n in split(9)["notices"])
    assert "Рейс не найден" in split(99999, 404)["error"]
    split("0", 400)
    assert "Нет более ранних замеров" in preview(server, "2026-09", 422)["error"]
    preview(server, "2026-13", 400)
    request(server, "/api/billing_apply.php?period=2026-10", 405)
    assert preview(server, "2027-01")["clients"] == []
    assert apply(server, period="2027-01")["total_after"] == "0.00"
    report = request(server, "/load_report.php?month=2026-10").decode()
    assert "Загрузка машин по весу" in report and "5,7" in report and "94,3" in report


def verify_billing(project, db, first, second):
    initial = snapshot(db)
    plan = preview(first)
    assert snapshot(db) == initial
    assert (plan["total_before"], plan["total_after"]) == ("454610.78", "454610.80")
    assert {c["invoice_id"]: c["after"] for c in plan["clients"]} == EXPECTED
    assert sum(n["type"] == "estimated" for n in plan["notices"]) == 8

    db.execute("UPDATE trips SET cost = cost + 1 WHERE id = 11")
    db.commit()
    apply(first, plan["preview_version"], 409)
    assert snapshot(db) == initial
    db.execute("UPDATE trips SET cost = cost - 1 WHERE id = 11")
    db.commit()

    db.execute("BEGIN IMMEDIATE")
    try:
        assert "База занята" in apply(first, plan["preview_version"], 503)["error"]
    finally:
        db.rollback()

    db.executescript("""CREATE TRIGGER fail_apply BEFORE INSERT ON invoice_lines
        WHEN NEW.invoice_id = 10 BEGIN SELECT RAISE(ABORT, 'test rollback'); END;""")
    apply(first, plan["preview_version"], 500)
    assert snapshot(db) == initial
    db.execute("DROP TRIGGER fail_apply")
    db.commit()

    results = simultaneously(lambda: apply(first, plan["preview_version"]),
                             lambda: apply(second, plan["preview_version"]))
    adjusted, repeat = sorted(results, key=lambda r: r["updated"], reverse=True)
    assert (adjusted["created"], adjusted["updated"], repeat["created"], repeat["updated"]) == (0, 6, 0, 0)
    assert {r["invoice_id"]: r["exported_at"] is not None for r in adjusted["review"]} == {
        8: True, 9: False, 10: True,
    }
    final = snapshot(db)
    assert [row for row in final[0] if row[2] == "2026-09"] == [row for row in initial[0] if row[2] == "2026-09"]
    assert [row for row in final[1] if row[1] <= 6] == [row for row in initial[1] if row[1] <= 6]
    assert apply(first)["updated"] == 0 and snapshot(db) == final
    rows_a, rows_b = simultaneously(lambda: export(first), lambda: export(second))
    assert sorted([len(rows_a), len(rows_b)]) == [0, 3]
    assert {row[0] for row in rows_a + rows_b} == {"9"}
    assert all("," in row[-1] for row in rows_a + rows_b)
    assert any(row[4] == "КЗН-1106" and row[-1] == "16666,67" for row in rows_a + rows_b)

    subprocess.run([PHP, "bin/reset-db.php"], cwd=project, check=True, stdout=subprocess.DEVNULL)
    plan = preview(first)
    assert len(export(second)) == 3
    apply(first, plan["preview_version"], 409)
    # После сброса открываем новый файл, поскольку старое соединение держит прежний.
    with sqlite3.connect(project / "data/app.sqlite") as fresh:
        fresh.execute("UPDATE trips SET status = 'cancelled' WHERE departure_date LIKE '2026-10%'")
        fresh.commit()
        original = snapshot(fresh)
        assert all(entry["operation"] == "skipped" for entry in preview(first)["clients"])
        assert apply(first)["updated"] == 0 and snapshot(fresh) == original
        fresh.execute("UPDATE trips SET status = 'planned' WHERE id = 11")
        fresh.execute("DELETE FROM invoice_lines WHERE invoice_id = 12")
        fresh.execute("DELETE FROM invoices WHERE id = 12")
        fresh.commit()
        version = preview(first)["preview_version"]
        result = apply(first, version)
        assert result["created"] == 1
        assert apply(first, version)["created"] == 0
        assert fresh.execute("SELECT status FROM invoices WHERE client_id = 1 AND period = '2026-10'").fetchone() == ("draft",)


def verify_export_line_order(db, server):
    period = "2027-02"
    with db:
        db.executemany("""INSERT INTO trips (id, number, departure_date, cost, status)
            VALUES (?, ?, ?, 100, 'delivered')""",
                       [(101, "ТЕСТ-101", "2027-02-02 10:00"), (102, "ТЕСТ-102", "2027-02-01 10:00")])
        db.executemany("INSERT INTO cargo (trip_id, client_id, weight_kg, volume_m3) VALUES (?, 4, 100, 1)",
                       [(101,), (102,)])
        db.execute("INSERT INTO invoices (id, client_id, period, status, total) VALUES (101, 4, ?, 'sent', 200)",
                   (period,))
        db.executemany("INSERT INTO invoice_lines (invoice_id, trip_id, amount) VALUES (101, ?, 100)",
                       [(101,), (102,)])

    original = snapshot(db)
    assert apply(server, period=period)["updated"] == 0 and snapshot(db) == original

    with db:
        db.execute("UPDATE trips SET cost = 120 WHERE id = 102")
    plan = preview(server, period)
    assert apply(server, plan["preview_version"], period=period)["updated"] == 1
    updated = snapshot(db)
    assert apply(server, plan["preview_version"], period=period)["updated"] == 0 and snapshot(db) == updated
    rows = [row for row in export(server) if row[0] == "101"]
    assert [(row[4], row[5]) for row in rows] == [("ТЕСТ-102", "120,00"), ("ТЕСТ-101", "100,00")]


def verify_billing_amount_precision(db, server):
    period = "2027-03"
    with db:
        db.executemany("""INSERT INTO trips (id, number, departure_date, cost, status)
            VALUES (?, ?, ?, ?, 'delivered')""",
                       [(103, "ТЕСТ-103", "2027-03-01 10:00", "60000000000000.03"),
                        (104, "ТЕСТ-104", "2027-03-02 10:00", "60000000000000.00")])
        db.executemany("INSERT INTO cargo (trip_id, client_id, weight_kg, volume_m3) VALUES (?, 4, 1, 0.000001)",
                       [(103,), (104,)])

    original = snapshot(db)
    for cost in ("60000000000000.03", "60000000000000.04"):
        with db:
            db.execute("UPDATE trips SET cost = ? WHERE id = 103", (cost,))
        assert "с точностью до копейки" in preview(server, period, 422)["error"]
        assert "с точностью до копейки" in apply(server, expected=422, period=period)["error"]
        assert snapshot(db) == original

    with db:
        db.execute("UPDATE trips SET cost = 60000000000000.25 WHERE id IN (103, 104)")
    plan = preview(server, period)
    assert plan["total_after"] == "120000000000000.50"
    result = apply(server, plan["preview_version"], period=period)
    assert result["created"] == 1
    saved = snapshot(db)
    repeat = apply(server, period=period)
    assert repeat["total_before"] == repeat["total_after"] == plan["total_after"]
    assert repeat["created"] == repeat["updated"] == 0 and snapshot(db) == saved
    invoice_id = result["changes"][0]["invoice_id"]
    with db:
        db.execute("UPDATE invoices SET status = 'sent' WHERE id = ?", (invoice_id,))
    amounts = [row[5] for row in export(server) if row[0] == str(invoice_id)]
    assert amounts == ["60000000000000,25", "60000000000000,25"]


with ExitStack() as stack:
    project = Path(stack.enter_context(tempfile.TemporaryDirectory()))
    for folder in ("bin", "lib", "public"):
        shutil.copytree(ROOT / folder, project / folder)
    data = project / "data"
    data.mkdir()
    for filename in ("schema.sql", "seed.sql"):
        shutil.copyfile(ROOT / "data" / filename, data / filename)
    subprocess.run([PHP, "bin/reset-db.php"], cwd=project, check=True, stdout=subprocess.DEVNULL)
    db = sqlite3.connect(data / "app.sqlite")
    stack.callback(db.close)
    db.execute("DROP INDEX invoices_client_period")
    db.execute("DROP INDEX invoice_lines_invoice_trip")
    db.commit()
    subprocess.run([PHP, "bin/migrate-db.php"], cwd=project, check=True, stdout=subprocess.DEVNULL)
    servers = [start_server(stack, project) for _ in range(2)]
    verify_trip_split(servers[0])
    verify_billing(project, db, *servers)
    with sqlite3.connect(data / "app.sqlite") as fresh:
        verify_export_line_order(fresh, servers[0])
        verify_billing_amount_precision(fresh, servers[0])
    print("API, migration, October, rollback, concurrent applies/exports, weight report, "
          "CSV order and billing precision passed.")
