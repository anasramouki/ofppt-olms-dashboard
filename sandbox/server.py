#!/usr/bin/env python3
"""
Local Moodle Sandbox Server for testing local_ofpptdashboard.

Queries sandbox/moodle_ofppt.db (authentic mdl_* + mdl_local_ofppt_* tables),
enforces strict per-profile isolation, serves cascading filter & KPI JSON APIs,
generates real 2-sheet .xlsx Excel workbooks (pure stdlib OOXML), and serves
printable institutional OFPPT PDF reports + Mgmt 3 admin updates.
"""

import datetime
import hashlib
import hmac
import html
import io
import json
import math
import os
import secrets
import sqlite3
import time
import urllib.parse
import zipfile
from http import cookies
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from xml.sax.saxutils import escape as xml_escape

SESSIONS: dict[str, dict] = {}
SESSION_COOKIE_NAME = "OFPPT_SESSION"
SESSION_TTL = 8 * 3600


def verify_password(plain: str, stored: str) -> bool:
    parts = (stored or "").split("$")
    if len(parts) != 4 or parts[0] != "pbkdf2_sha256":
        return False
    iters = int(parts[1])
    salt = parts[2]
    expected = parts[3]
    actual = hashlib.pbkdf2_hmac("sha256", plain.encode("utf-8"), salt.encode("utf-8"), iters).hex()
    return hmac.compare_digest(actual, expected)


def resolve_user_profiles(conn: sqlite3.Connection, userid: int) -> list[str]:
    rows = conn.execute(
        """SELECT DISTINCT r.shortname
           FROM mdl_role_assignments ra
           JOIN mdl_role r ON r.id = ra.roleid
           WHERE ra.userid = ?""",
        (userid,),
    ).fetchall()
    shortnames = {r["shortname"] for r in rows}
    profiles = []
    if "mgmt3" in shortnames:
        return ["mgmt3", "mgmt2", "mgmt1", "formateur", "stagiaire"]
    if "mgmt2" in shortnames:
        profiles.append("mgmt2")
    if "mgmt1" in shortnames:
        profiles.append("mgmt1")
    if "editingteacher" in shortnames or "teacher" in shortnames:
        profiles.append("formateur")
    if "student" in shortnames:
        profiles.append("stagiaire")
    return profiles

BASE_DIR = os.path.dirname(os.path.abspath(__file__))
DB_PATH = os.path.join(BASE_DIR, "moodle_ofppt.db")
CSS_PATH = os.path.abspath(os.path.join(BASE_DIR, "..", "local", "ofpptdashboard", "styles.css"))
INDEX_HTML = os.path.join(BASE_DIR, "index.html")

HOST = "127.0.0.1"
PORT = 8088

PROFILE_LABELS = {
    "stagiaire": "Stagiaire",
    "formateur": "Formateur",
    "mgmt1": "Management Niv. 1 — Directeur Complexe / EFP",
    "mgmt2": "Management Niv. 2 — Direction Régionale (DR / SCQ)",
    "mgmt3": "Management Niv. 3 — Administration Centrale",
}


def get_conn() -> sqlite3.Connection:
    conn = sqlite3.connect(DB_PATH)
    conn.row_factory = sqlite3.Row
    return conn


def format_duration(seconds: int) -> str:
    if seconds <= 0:
        return "0m"
    h = seconds // 3600
    m = (seconds % 3600) // 60
    return f"{h}h {m:02d}m" if h > 0 else f"{max(1, m)}m"


def perf_index(conn_rate: float, prog: float, succ: float, att: float) -> float:
    return round(min(100.0, max(0.0, 0.25 * conn_rate + 0.25 * prog + 0.30 * succ + 0.20 * att)), 1)


def classify_perf(score: float) -> dict:
    if score >= 75.0:
        return {"status": "acheve", "label": "Performant", "badge": "ofppt-badge-performant"}
    if score >= 50.0:
        return {"status": "en_cours", "label": "À surveiller", "badge": "ofppt-badge-surveiller"}
    return {"status": "en_difficulte", "label": "En difficulté", "badge": "ofppt-badge-difficulte"}


def classify_progress(prog: float, grade: float | None) -> tuple[str, str, str]:
    if grade is not None and grade < 10.0:
        return "en_difficulte", "En difficulté", "ofppt-badge-difficulte"
    if prog >= 100.0:
        return "acheve", "Achevé", "ofppt-badge-performant"
    if prog <= 0.0:
        return "non_commence", "Non commencé", "ofppt-badge-surveiller"
    if prog < 30.0:
        return "en_difficulte", "En difficulté", "ofppt-badge-difficulte"
    return "en_cours", "En cours", "ofppt-badge-surveiller"


def q_in(ids: list[int]) -> str:
    return ",".join(["?"] * len(ids))


def get_courseids_under_categories(conn: sqlite3.Connection, catids: list[int]) -> list[int]:
    if not catids:
        return []
    rows = conn.execute(
        f"SELECT id, path FROM mdl_course_categories WHERE id IN ({q_in(catids)})",
        catids,
    ).fetchall()
    if not rows:
        return []
    conds, params = [], []
    for r in rows:
        conds.append("(cc.id = ? OR cc.path LIKE ?)")
        params.extend([r["id"], r["path"] + "/%"])
    sql = f"""
        SELECT DISTINCT c.id
          FROM mdl_course c
          JOIN mdl_course_categories cc ON cc.id = c.category
         WHERE c.id <> 1 AND ({' OR '.join(conds)})
    """
    return [r["id"] for r in conn.execute(sql, params).fetchall()]


def resolve_ancestors(conn: sqlite3.Connection, courseids: list[int]) -> dict:
    res = {"drids": [], "efpids": [], "secteurids": [], "filiereids": []}
    if not courseids:
        return res
    rows = conn.execute(
        f"""SELECT DISTINCT cc.path
              FROM mdl_course c
              JOIN mdl_course_categories cc ON cc.id = c.category
             WHERE c.id IN ({q_in(courseids)})""",
        courseids,
    ).fetchall()
    for r in rows:
        parts = [int(p) for p in r["path"].split("/") if p]
        if len(parts) > 0:
            res["drids"].append(parts[0])
        if len(parts) > 1:
            res["efpids"].append(parts[1])
        if len(parts) > 2:
            res["secteurids"].append(parts[2])
        if len(parts) > 3:
            res["filiereids"].append(parts[3])
    return {k: sorted(set(v)) for k, v in res.items()}


def get_demo_accounts(conn: sqlite3.Connection) -> list[dict]:
    accounts = []
    specs = [
        ("mgmt3", "admin.central", "Admin Central (12 DR)"),
        ("mgmt2", "dr.casablanca", "DR Casablanca-Settat (Mgmt 2)"),
        ("mgmt2", "dr.rabat", "DR Rabat-Salé-Kénitra (Mgmt 2)"),
        ("mgmt1", "dir.sidimaarouf", "Dir. ISTA Sidi Maarouf [Performant]"),
        ("mgmt1", "dir.tetouan", "Dir. ISTA Tétouan [En difficulté]"),
        ("formateur", "form.karim.bennani", "Formateur Digital — Sidi Maarouf [Performant]"),
        ("formateur", "form.amine.chakiri", "Formateur Industrie — CMC Casa [Moyen]"),
        ("formateur", "form.mehdi.haddad", "Formateur Commerce — ISTA Tétouan [En difficulté]"),
        ("formateur", "form.31.berrada", "Formateur Tourisme — Ouarzazate [En difficulté]"),
        ("stagiaire", "stag.001", "Stagiaire DEV — Sidi Maarouf (stag.001)"),
        ("stagiaire", "stag.036", "Stagiaire DEV — Rabat [Excellence ~19/20]"),
        ("stagiaire", "stag.146", "Stagiaire ID — CMC Agadir [Excellence ~19/20]"),
        ("stagiaire", "stag.106", "Stagiaire Élec. — Khouribga [En difficulté ~5.6/20]"),
        ("stagiaire", "stag.064", "Stagiaire Comm. — Tétouan [En difficulté ~6.2/20]"),
    ]
    for profile, uname, label in specs:
        u = conn.execute("SELECT id, firstname, lastname FROM mdl_user WHERE username = ?", (uname,)).fetchone()
        if u:
            accounts.append({
                "userid": u["id"],
                "username": uname,
                "profile": profile,
                "label": label,
                "fullname": f"{u['firstname']} {u['lastname']}",
            })
    return accounts


def enforce_scope(conn: sqlite3.Connection, userid: int, profile: str, raw: dict) -> dict:
    now = int(time.time())
    f = {
        "drid": int(raw.get("drid", 0) or 0),
        "efpid": int(raw.get("efpid", 0) or 0),
        "secteurid": int(raw.get("secteurid", 0) or 0),
        "filiereid": int(raw.get("filiereid", 0) or 0),
        "courseid": int(raw.get("courseid", 0) or 0),
        "groupid": int(raw.get("groupid", 0) or 0),
        "trainerid": int(raw.get("trainerid", 0) or 0),
        "studentid": int(raw.get("studentid", 0) or 0),
        "datefrom": int(raw.get("datefrom", 0) or (now - 90 * 86400)),
        "dateto": int(raw.get("dateto", 0) or now),
        "status": str(raw.get("status", "") or ""),
        "compareby": str(raw.get("compareby", "") or ""),
        "search": str(raw.get("search", "") or "").strip(),
        "sortby": str(raw.get("sortby", "") or ""),
        "sortdir": "ASC" if str(raw.get("sortdir", "DESC")).upper() == "ASC" else "DESC",
        "page": max(0, int(raw.get("page", 0) or 0)),
        "perpage": min(100, max(5, int(raw.get("perpage", 20) or 20))),
    }
    if f["datefrom"] <= 0:
        f["datefrom"] = now - 90 * 86400
    if f["dateto"] <= 0 or f["dateto"] < f["datefrom"]:
        f["dateto"] = now

    locked = {k: False for k in ["drid", "efpid", "secteurid", "filiereid", "courseid", "groupid", "trainerid", "studentid"]}
    allowed_drids, allowed_efpids, allowed_courseids, allowed_userids = [], [], [], []

    if profile == "stagiaire":
        for k in ["drid", "efpid", "secteurid", "filiereid", "groupid", "studentid"]:
            locked[k] = True
        f["studentid"] = userid
        allowed_userids = [userid]
        allowed_courseids = [
            r["courseid"]
            for r in conn.execute(
                """SELECT DISTINCT e.courseid FROM mdl_user_enrolments ue
                   JOIN mdl_enrol e ON e.id = ue.enrolid
                   WHERE ue.userid = ? AND e.courseid <> 1""",
                (userid,),
            ).fetchall()
        ]
        anc = resolve_ancestors(conn, allowed_courseids)
        allowed_drids = anc["drids"]
        allowed_efpids = anc["efpids"]
        f["drid"] = allowed_drids[0] if allowed_drids else 0
        f["efpid"] = allowed_efpids[0] if allowed_efpids else 0
        f["secteurid"] = anc["secteurids"][0] if anc["secteurids"] else 0
        f["filiereid"] = anc["filiereids"][0] if anc["filiereids"] else 0
        if allowed_courseids:
            my_grp = conn.execute(
                f"""SELECT g.id FROM mdl_groups g
                    JOIN mdl_groups_members gm ON gm.groupid = g.id
                    WHERE gm.userid = ? AND g.courseid IN ({q_in(allowed_courseids)})
                    ORDER BY g.name ASC LIMIT 1""",
                [userid] + allowed_courseids,
            ).fetchone()
            f["groupid"] = my_grp["id"] if my_grp else 0

    elif profile == "formateur":
        for k in ["drid", "efpid", "trainerid"]:
            locked[k] = True
        f["trainerid"] = userid
        allowed_courseids = [
            r["cid"]
            for r in conn.execute(
                """SELECT DISTINCT ctx.instanceid AS cid
                   FROM mdl_role_assignments ra
                   JOIN mdl_role r ON r.id = ra.roleid AND r.shortname = 'editingteacher'
                   JOIN mdl_context ctx ON ctx.id = ra.contextid AND ctx.contextlevel = 50
                   WHERE ra.userid = ?""",
                (userid,),
            ).fetchall()
        ]
        anc = resolve_ancestors(conn, allowed_courseids)
        allowed_drids = anc["drids"]
        allowed_efpids = anc["efpids"]
        f["drid"] = allowed_drids[0] if allowed_drids else 0
        f["efpid"] = allowed_efpids[0] if allowed_efpids else 0

    elif profile == "mgmt1":
        locked["drid"] = True
        locked["efpid"] = True
        allowed_efpids = [
            r["instanceid"]
            for r in conn.execute(
                """SELECT DISTINCT ctx.instanceid
                   FROM mdl_role_assignments ra
                   JOIN mdl_role r ON r.id = ra.roleid AND r.shortname = 'mgmt1'
                   JOIN mdl_context ctx ON ctx.id = ra.contextid AND ctx.contextlevel = 40
                   WHERE ra.userid = ?""",
                (userid,),
            ).fetchall()
        ]
        if not allowed_efpids:
            allowed_efpids = [r["id"] for r in conn.execute("SELECT id FROM mdl_course_categories WHERE depth = 2").fetchall()]
        if f["efpid"] not in allowed_efpids:
            f["efpid"] = allowed_efpids[0] if allowed_efpids else 0
        p_row = conn.execute("SELECT parent FROM mdl_course_categories WHERE id = ?", (f["efpid"],)).fetchone()
        f["drid"] = p_row["parent"] if p_row else 0
        allowed_drids = [f["drid"]] if f["drid"] else []
        allowed_courseids = get_courseids_under_categories(conn, [f["efpid"]] if f["efpid"] else allowed_efpids)

    elif profile == "mgmt2":
        locked["drid"] = True
        allowed_drids = [
            r["instanceid"]
            for r in conn.execute(
                """SELECT DISTINCT ctx.instanceid
                   FROM mdl_role_assignments ra
                   JOIN mdl_role r ON r.id = ra.roleid AND r.shortname = 'mgmt2'
                   JOIN mdl_context ctx ON ctx.id = ra.contextid AND ctx.contextlevel = 40
                   WHERE ra.userid = ?""",
                (userid,),
            ).fetchall()
        ]
        if not allowed_drids:
            allowed_drids = [r["id"] for r in conn.execute("SELECT id FROM mdl_course_categories WHERE depth = 1").fetchall()]
        if f["drid"] not in allowed_drids:
            f["drid"] = allowed_drids[0] if allowed_drids else 0
        allowed_efpids = [
            r["id"] for r in conn.execute("SELECT id FROM mdl_course_categories WHERE parent = ?", (f["drid"],)).fetchall()
        ]
        if f["efpid"] and f["efpid"] not in allowed_efpids:
            f["efpid"] = 0
        allowed_courseids = get_courseids_under_categories(conn, [f["efpid"]] if f["efpid"] else [f["drid"]])

    else:  # mgmt3
        allowed_drids = [r["id"] for r in conn.execute("SELECT id FROM mdl_course_categories WHERE depth = 1").fetchall()]
        allowed_efpids = (
            [r["id"] for r in conn.execute("SELECT id FROM mdl_course_categories WHERE parent = ?", (f["drid"],)).fetchall()]
            if f["drid"]
            else [r["id"] for r in conn.execute("SELECT id FROM mdl_course_categories WHERE depth = 2").fetchall()]
        )
        top = [f["filiereid"]] if f["filiereid"] else ([f["secteurid"]] if f["secteurid"] else ([f["efpid"]] if f["efpid"] else ([f["drid"]] if f["drid"] else [])))
        allowed_courseids = (
            get_courseids_under_categories(conn, top)
            if top
            else [r["id"] for r in conn.execute("SELECT id FROM mdl_course WHERE id <> 1").fetchall()]
        )

    # Apply downstream narrowing (expanding canonical Secteur/Filiere names across DR/EFP scope)
    if allowed_courseids:
        narrow_cats = []
        if f["filiereid"] and not locked["filiereid"]:
            narrow_cats = expand_equivalent_catids(conn, f["filiereid"], 4)
        elif f["secteurid"] and not locked["secteurid"]:
            narrow_cats = expand_equivalent_catids(conn, f["secteurid"], 3)
        elif f["efpid"] and not locked["efpid"]:
            narrow_cats = [f["efpid"]]
        if narrow_cats:
            sub = set(get_courseids_under_categories(conn, narrow_cats))
            allowed_courseids = [c for c in allowed_courseids if c in sub]
        if f["courseid"]:
            allowed_courseids = [f["courseid"]] if f["courseid"] in allowed_courseids else []
        if f["groupid"] and not locked["groupid"]:
            gc = conn.execute("SELECT courseid FROM mdl_groups WHERE id = ?", (f["groupid"],)).fetchone()
            if gc:
                allowed_courseids = [gc["courseid"]] if gc["courseid"] in allowed_courseids else []
        if f["trainerid"]:
            tcids = {
                r["cid"]
                for r in conn.execute(
                    """SELECT DISTINCT ctx.instanceid AS cid
                       FROM mdl_role_assignments ra
                       JOIN mdl_role r ON r.id = ra.roleid AND r.shortname = 'editingteacher'
                       JOIN mdl_context ctx ON ctx.id = ra.contextid AND ctx.contextlevel = 50
                       WHERE ra.userid = ?""",
                    (f["trainerid"],),
                ).fetchall()
            }
            allowed_courseids = [c for c in allowed_courseids if c in tcids]
        if f["studentid"] and not locked["studentid"]:
            scids = {
                r["courseid"]
                for r in conn.execute(
                    """SELECT DISTINCT e.courseid FROM mdl_user_enrolments ue
                       JOIN mdl_enrol e ON e.id = ue.enrolid
                       WHERE ue.userid = ? AND e.courseid <> 1""",
                    (f["studentid"],),
                ).fetchall()
            }
            allowed_courseids = [c for c in allowed_courseids if c in scids]

    return {
        "userid": userid,
        "profile": profile,
        "filters": f,
        "locked": locked,
        "allowed_drids": allowed_drids,
        "allowed_efpids": allowed_efpids,
        "allowed_courseids": allowed_courseids,
        "allowed_userids": allowed_userids,
    }


def expand_equivalent_catids(conn: sqlite3.Connection, catid: int, depth: int) -> list[int]:
    row = conn.execute("SELECT name FROM mdl_course_categories WHERE id = ?", (catid,)).fetchone()
    if not row:
        return [catid]
    target = row["name"].strip().lower()
    rows = conn.execute("SELECT id, name FROM mdl_course_categories WHERE depth = ?", (depth,)).fetchall()
    matched = [r["id"] for r in rows if r["name"].strip().lower() == target]
    return matched or [catid]


def get_cascade_options(conn: sqlite3.Connection, scope: dict) -> dict:
    f = scope["filters"]
    locked = scope["locked"]

    def cat_opts(ids: list[int], sel: int, dedup: bool = False) -> list[dict]:
        if not ids:
            return []
        rows = conn.execute(
            f"SELECT id, name FROM mdl_course_categories WHERE id IN ({q_in(ids)}) ORDER BY name ASC, id ASC",
            ids,
        ).fetchall()
        sel_name = ""
        if dedup and sel:
            for r in rows:
                if r["id"] == sel:
                    sel_name = r["name"].strip().lower()
                    break
        out, seen = [], set()
        for r in rows:
            norm = r["name"].strip().lower()
            if dedup and norm in seen:
                continue
            seen.add(norm)
            is_sel = (norm == sel_name) if (dedup and sel_name) else (r["id"] == sel)
            out.append({"id": r["id"], "name": r["name"], "selected": is_sel})
        return out

    def children_of(pids: list[int]) -> list[int]:
        if not pids:
            return []
        return [
            r["id"]
            for r in conn.execute(
                f"SELECT id FROM mdl_course_categories WHERE parent IN ({q_in(pids)}) ORDER BY name ASC",
                pids,
            ).fetchall()
        ]

    efpids = children_of([f["drid"]]) if f["drid"] else scope["allowed_efpids"]
    efpids = [e for e in efpids if e in scope["allowed_efpids"]] or scope["allowed_efpids"]
    secids = children_of([f["efpid"]]) if f["efpid"] else children_of(efpids)
    if f["secteurid"]:
        equiv_sec = [s for s in expand_equivalent_catids(conn, f["secteurid"], 3) if s in secids]
        filids = children_of(equiv_sec or [f["secteurid"]])
    else:
        filids = children_of(secids)

    cids = scope["allowed_courseids"]
    modules, groupes, formateurs, stagiaires = [], [], [], []
    if cids:
        modules = [
            {"id": r["id"], "name": r["fullname"], "selected": r["id"] == f["courseid"]}
            for r in conn.execute(
                f"SELECT id, fullname FROM mdl_course WHERE id IN ({q_in(cids)}) ORDER BY fullname ASC",
                cids,
            ).fetchall()
        ]
        groupes = [
            {"id": r["id"], "name": r["name"], "selected": r["id"] == f["groupid"]}
            for r in conn.execute(
                f"SELECT id, name FROM mdl_groups WHERE courseid IN ({q_in(cids)}) ORDER BY name ASC",
                cids,
            ).fetchall()
        ]
        formateurs = [
            {"id": r["id"], "name": f"{r['firstname']} {r['lastname']}", "selected": r["id"] == f["trainerid"]}
            for r in conn.execute(
                f"""SELECT DISTINCT u.id, u.firstname, u.lastname
                    FROM mdl_user u
                    JOIN mdl_role_assignments ra ON ra.userid = u.id
                    JOIN mdl_role r ON r.id = ra.roleid AND r.shortname = 'editingteacher'
                    JOIN mdl_context ctx ON ctx.id = ra.contextid AND ctx.contextlevel = 50
                    WHERE ctx.instanceid IN ({q_in(cids)})
                    ORDER BY u.lastname ASC""",
                cids,
            ).fetchall()
        ]
        if scope["allowed_userids"]:
            stagiaires = [
                {"id": r["id"], "name": f"{r['firstname']} {r['lastname']}", "selected": r["id"] == f["studentid"]}
                for r in conn.execute(
                    f"SELECT id, firstname, lastname FROM mdl_user WHERE id IN ({q_in(scope['allowed_userids'])})",
                    scope["allowed_userids"],
                ).fetchall()
            ]
        else:
            params = list(cids)
            gjoin = ""
            if f["groupid"]:
                gjoin = "JOIN mdl_groups_members gm ON gm.userid = u.id AND gm.groupid = ?"
                params = [f["groupid"]] + params
            stagiaires = [
                {"id": r["id"], "name": f"{r['firstname']} {r['lastname']}", "selected": r["id"] == f["studentid"]}
                for r in conn.execute(
                    f"""SELECT DISTINCT u.id, u.firstname, u.lastname
                        FROM mdl_user u
                        JOIN mdl_role_assignments ra ON ra.userid = u.id
                        JOIN mdl_role r ON r.id = ra.roleid AND r.shortname = 'student'
                        JOIN mdl_context ctx ON ctx.id = ra.contextid AND ctx.contextlevel = 50
                        {gjoin}
                        WHERE ctx.instanceid IN ({q_in(cids)})
                        ORDER BY u.lastname ASC""",
                    params,
                ).fetchall()
            ]

    return {
        "dr": {"options": cat_opts(scope["allowed_drids"], f["drid"]), "locked": locked["drid"]},
        "efp": {"options": cat_opts(efpids, f["efpid"]), "locked": locked["efpid"]},
        "secteur": {"options": cat_opts(secids, f["secteurid"], dedup=True), "locked": locked["secteurid"]},
        "filiere": {"options": cat_opts(filids, f["filiereid"], dedup=True), "locked": locked["filiereid"]},
        "module": {"options": modules, "locked": locked["courseid"]},
        "groupe": {"options": groupes, "locked": locked["groupid"]},
        "formateur": {"options": formateurs, "locked": locked["trainerid"]},
        "stagiaire": {"options": stagiaires, "locked": locked["studentid"]},
    }


def get_role_users(conn: sqlite3.Connection, cids: list[int], shortname: str, specific_uid: int = 0, groupid: int = 0) -> list[int]:
    if specific_uid:
        return [specific_uid]
    if not cids:
        return []
    gjoin = ""
    params = [shortname]
    if groupid:
        gjoin = "JOIN mdl_groups_members gm ON gm.userid = u.id AND gm.groupid = ?"
        params.append(groupid)
    params.extend(cids)
    rows = conn.execute(
        f"""SELECT DISTINCT u.id
            FROM mdl_user u
            JOIN mdl_role_assignments ra ON ra.userid = u.id
            JOIN mdl_role r ON r.id = ra.roleid AND r.shortname = ?
            JOIN mdl_context ctx ON ctx.id = ra.contextid AND ctx.contextlevel = 50
            {gjoin}
            WHERE ctx.instanceid IN ({q_in(cids)})""",
        params,
    ).fetchall()
    return [r["id"] for r in rows]


def get_active_users(conn: sqlite3.Connection, cids: list[int], uids: list[int], df: int, dt: int) -> list[int]:
    if not cids or not uids:
        return []
    rows = conn.execute(
        f"""SELECT DISTINCT userid FROM mdl_local_ofppt_sessions
            WHERE courseid IN ({q_in(cids)}) AND userid IN ({q_in(uids)})
              AND session_start >= ? AND session_start <= ?""",
        cids + uids + [df, dt],
    ).fetchall()
    return [r["userid"] for r in rows]


def get_cohort_metrics(conn: sqlite3.Connection, cids: list[int], uids: list[int]) -> dict:
    if not cids or not uids:
        return {"avg_progress": 0.0, "completion_rate": 0.0, "avg_grade": 0.0, "success_rate": 0.0}
    progs = conn.execute(
        f"""SELECT cm.course, cmc.userid, COUNT(cm.id) AS total,
                   SUM(CASE WHEN cmc.completionstate IN (1,2) THEN 1 ELSE 0 END) AS done
              FROM mdl_course_modules cm
              JOIN mdl_course_modules_completion cmc ON cmc.coursemoduleid = cm.id
             WHERE cm.course IN ({q_in(cids)}) AND cmc.userid IN ({q_in(uids)})
             GROUP BY cm.course, cmc.userid""",
        cids + uids,
    ).fetchall()
    psum, pcnt, pcomp = 0.0, 0, 0
    for r in progs:
        if r["total"] > 0:
            pct = (r["done"] / r["total"]) * 100.0
            psum += pct
            pcnt += 1
            if pct >= 100.0:
                pcomp += 1

    # Official grades from eNote (mdl_local_ofppt_enote_grades)
    g = conn.execute(
        f"""SELECT COUNT(eg.id) AS cnt,
                   AVG(eg.note_finale) AS avg20,
                   SUM(CASE WHEN eg.note_finale >= 10.0 THEN 1 ELSE 0 END) AS passed
              FROM mdl_local_ofppt_enote_grades eg
             WHERE eg.courseid IN ({q_in(cids)})
               AND eg.userid IN ({q_in(uids)})""",
        cids + uids,
    ).fetchone()
    cnt = g["cnt"] or 0
    return {
        "avg_progress": round(psum / pcnt, 1) if pcnt else 0.0,
        "completion_rate": round((pcomp / pcnt) * 100.0, 1) if pcnt else 0.0,
        "avg_grade": round(g["avg20"] or 0.0, 2),
        "success_rate": round(((g["passed"] or 0) / cnt) * 100.0, 1) if cnt else 0.0,
    }


def get_attendance(conn: sqlite3.Connection, cids: list[int], uids: list[int], df: int, dt: int) -> float:
    if not cids or not uids:
        return 0.0
    weeks = max(1, math.ceil((dt - df) / (7 * 86400)))
    rows = conn.execute(
        f"""SELECT userid, COUNT(id) AS cnt FROM mdl_local_ofppt_sessions
            WHERE courseid IN ({q_in(cids)}) AND userid IN ({q_in(uids)})
              AND session_start >= ? AND session_start <= ?
            GROUP BY userid""",
        cids + uids + [df, dt],
    ).fetchall()
    by_u = {r["userid"]: r["cnt"] for r in rows}
    total = sum(min(100.0, (by_u.get(u, 0) / weeks) * 100.0) for u in uids)
    return round(total / len(uids), 1)


def get_tickets(conn: sqlite3.Connection, cids: list[int], efpids: list[int], df: int, dt: int, userid: int = 0, rtype: str = "") -> dict:
    where = ["timecreated >= ?", "timecreated <= ?"]
    params: list = [df, dt]
    if userid:
        where.append("userid = ?")
        params.append(userid)
    if rtype:
        where.append("role_type = ?")
        params.append(rtype)
    if cids and efpids:
        where.append(f"(courseid IN ({q_in(cids)}) OR efp_id IN ({q_in(efpids)}))")
        params.extend(cids + efpids)
    elif cids:
        where.append(f"courseid IN ({q_in(cids)})")
        params.extend(cids)
    elif efpids:
        where.append(f"efp_id IN ({q_in(efpids)})")
        params.extend(efpids)
    r = conn.execute(
        f"""SELECT COUNT(id) AS total,
                   SUM(CASE WHEN status = 'ouvert' THEN 1 ELSE 0 END) AS op,
                   SUM(CASE WHEN status = 'en_cours' THEN 1 ELSE 0 END) AS inp,
                   SUM(CASE WHEN status = 'resolu' THEN 1 ELSE 0 END) AS res,
                   SUM(CASE WHEN category = 'technique' THEN 1 ELSE 0 END) AS tech,
                   SUM(CASE WHEN category = 'pedagogique' THEN 1 ELSE 0 END) AS peda,
                   SUM(CASE WHEN severity = 'critique' THEN 1 ELSE 0 END) AS crit
              FROM mdl_local_ofppt_tickets WHERE {' AND '.join(where)}""",
        params,
    ).fetchone()
    tot = r["total"] or 0
    res = r["res"] or 0
    return {
        "total": tot,
        "open": r["op"] or 0,
        "in_progress": r["inp"] or 0,
        "resolved": res,
        "resolved_rate": round((res / tot) * 100.0, 1) if tot else 100.0,
        "technique": r["tech"] or 0,
        "pedagogique": r["peda"] or 0,
        "critical": r["crit"] or 0,
    }


def get_conn_trend(conn: sqlite3.Connection, cids: list[int], uids: list[int], df: int, dt: int) -> dict:
    if not cids or not uids:
        return {"labels": [], "values": []}
    rows = conn.execute(
        f"""SELECT strftime('%Y-%m-%d', session_start, 'unixepoch') AS d, COUNT(id) AS cnt
            FROM mdl_local_ofppt_sessions
            WHERE courseid IN ({q_in(cids)}) AND userid IN ({q_in(uids)})
              AND session_start >= ? AND session_start <= ?
            GROUP BY d ORDER BY d ASC""",
        cids + uids + [df, dt],
    ).fetchall()
    return {"labels": [r["d"] for r in rows], "values": [r["cnt"] for r in rows]}


def get_meta_stats(conn: sqlite3.Connection, cids: list[int], df: int, dt: int) -> dict:
    total = len(cids)
    if not total:
        return {"total": 0, "complete": 0, "incomplete": 0, "renewed": 0, "renewal_rate": 0.0}
    r = conn.execute(
        f"""SELECT SUM(CASE WHEN is_complete = 1 THEN 1 ELSE 0 END) AS comp,
                   SUM(CASE WHEN last_content_update >= ? AND last_content_update <= ? THEN 1 ELSE 0 END) AS ren
              FROM mdl_local_ofppt_course_meta WHERE courseid IN ({q_in(cids)})""",
        [df, dt] + cids,
    ).fetchone()
    comp = r["comp"] or 0
    ren = r["ren"] or 0
    return {
        "total": total,
        "complete": comp,
        "incomplete": max(0, total - comp),
        "renewed": ren,
        "renewal_rate": round((ren / total) * 100.0, 1),
    }


def finalize_table(columns: list[dict], rows: list[dict], f: dict, paginate: bool = True) -> dict:
    if f["status"]:
        rows = [r for r in rows if r.get("status") == f["status"]]
    if f["search"]:
        needle = f["search"].lower()
        rows = [r for r in rows if any(needle in str(v).lower() for v in r.values() if v is not None)]
    if f["sortby"]:
        key = f["sortby"]
        rev = f["sortdir"] != "ASC"
        def sort_key(item):
            v = item.get(key)
            if v is None:
                return (1, 0.0, "")
            if isinstance(v, (int, float)):
                return (0, float(v), "")
            return (0, 0.0, str(v).lower())
        rows = sorted(rows, key=sort_key, reverse=rev)
    total = len(rows)
    perpage = f["perpage"]
    page = f["page"]
    sliced = rows[page * perpage : (page + 1) * perpage] if paginate else rows
    return {
        "columns": columns,
        "rows": sliced,
        "total": total,
        "page": page,
        "perpage": perpage,
        "totalpages": max(1, math.ceil(total / perpage)),
    }


def compute_payload(conn: sqlite3.Connection, scope: dict, paginate: bool = True) -> dict:
    p = scope["profile"]
    f = scope["filters"]
    cids = scope["allowed_courseids"]
    if not cids:
        return {"kpis": [], "charts": {}, "table": {"columns": [], "rows": [], "total": 0, "page": 0, "perpage": 20, "totalpages": 1}}

    # ---------------- PROFIL 1: STAGIAIRE ----------------
    if p == "stagiaire":
        uid = f["studentid"]
        courses = conn.execute(
            f"SELECT id, fullname, shortname FROM mdl_course WHERE id IN ({q_in(cids)}) ORDER BY fullname ASC",
            cids,
        ).fetchall()
        rows, labels, ugrades, ggrades = [], [], [], []
        completed_cnt, prog_sum, tot_sec, tot_sess = 0, 0.0, 0, 0
        all_u, all_g = [], []

        for c in courses:
            cid = c["id"]
            pr = conn.execute(
                """SELECT COUNT(cm.id) AS t, SUM(CASE WHEN cmc.completionstate IN (1,2) THEN 1 ELSE 0 END) AS d
                   FROM mdl_course_modules cm
                   LEFT JOIN mdl_course_modules_completion cmc ON cmc.coursemoduleid = cm.id AND cmc.userid = ?
                   WHERE cm.course = ?""",
                (uid, cid),
            ).fetchone()
            prog = round((pr["d"] / pr["t"]) * 100.0, 1) if pr["t"] else 0.0
            erow = conn.execute(
                """SELECT note_cc, note_efm, note_finale FROM mdl_local_ofppt_enote_grades
                   WHERE courseid = ? AND userid = ?""",
                (cid, uid),
            ).fetchone()
            ug = erow["note_finale"] if erow else None
            gg = conn.execute(
                """SELECT AVG(eg.note_finale) AS g
                   FROM mdl_groups_members mg
                   JOIN mdl_groups gr ON gr.id = mg.groupid AND gr.courseid = ?
                   JOIN mdl_groups_members pg ON pg.groupid = gr.id
                   JOIN mdl_local_ofppt_enote_grades eg ON eg.courseid = gr.courseid AND eg.userid = pg.userid
                   WHERE mg.userid = ?""",
                (cid, uid),
            ).fetchone()["g"]
            ss = conn.execute(
                """SELECT COALESCE(SUM(duration_seconds), 0) AS dur, COUNT(id) AS cnt
                   FROM mdl_local_ofppt_sessions
                   WHERE userid = ? AND courseid = ? AND session_start >= ? AND session_start <= ?""",
                (uid, cid, f["datefrom"], f["dateto"]),
            ).fetchone()
            dur, scnt = ss["dur"], ss["cnt"]
            tot_sec += dur
            tot_sess += scnt
            prog_sum += prog
            if prog >= 100.0:
                completed_cnt += 1
            if ug is not None:
                all_u.append(ug)
            if gg is not None:
                all_g.append(gg)
            st, st_lbl, badge = classify_progress(prog, ug)
            rows.append({
                "entity": c["fullname"],
                "progress": prog,
                "grade": round(ug, 2) if ug is not None else None,
                "group_grade": round(gg, 2) if gg is not None else None,
                "time_spent": format_duration(dur),
                "status": st,
                "status_label": st_lbl,
                "badge_class": badge,
            })
            labels.append(c["shortname"])
            ugrades.append(round(ug, 1) if ug is not None else 0)
            ggrades.append(round(gg, 1) if gg is not None else 0)

        qs = conn.execute(
            f"""SELECT AVG(note_finale) AS av, MIN(note_finale) AS mn, MAX(note_finale) AS mx
                FROM mdl_local_ofppt_enote_grades
                WHERE courseid IN ({q_in(cids)}) AND userid = ?""",
            cids + [uid],
        ).fetchone()
        avg_g = round(sum(all_u) / len(all_u), 2) if all_u else round(qs["av"] or 0.0, 2)
        grp_g = round(sum(all_g) / len(all_g), 2) if all_g else 0.0
        avg_p = round(prog_sum / len(courses), 1) if courses else 0.0
        avg_sess = round(tot_sec / tot_sess) if tot_sess else 0

        # Consultation supports
        tot_mods = conn.execute(
            f"""SELECT m.name, COUNT(cm.id) AS c FROM mdl_course_modules cm
                JOIN mdl_modules m ON m.id = cm.module WHERE cm.course IN ({q_in(cids)}) GROUP BY m.name""",
            cids,
        ).fetchall()
        v_mods = conn.execute(
            f"""SELECT m.name, COUNT(DISTINCT cm.id) AS c FROM mdl_logstore_standard_log l
                JOIN mdl_course_modules cm ON cm.id = l.contextinstanceid
                JOIN mdl_modules m ON m.id = cm.module
                WHERE l.userid = ? AND l.courseid IN ({q_in(cids)}) AND l.contextlevel = 70
                  AND l.timecreated >= ? AND l.timecreated <= ?
                GROUP BY m.name""",
            [uid] + cids + [f["datefrom"], f["dateto"]],
        ).fetchall()
        tm = {r["name"]: r["c"] for r in tot_mods}
        vm = {r["name"]: r["c"] for r in v_mods}
        def pct_m(names):
            t = sum(tm.get(n, 0) for n in names)
            v = sum(min(tm.get(n, 0), vm.get(n, 0)) for n in names)
            return round((v / t) * 100.0, 1) if t else 0.0
        cons_vid, cons_pdf, cons_exo, cons_quiz = pct_m(["url", "page", "h5pactivity"]), pct_m(["resource"]), pct_m(["assign"]), pct_m(["quiz"])
        cons_all = round((cons_vid + cons_pdf + cons_exo + cons_quiz) / 4.0, 1)
        tks = get_tickets(conn, cids, [], f["datefrom"], f["dateto"], uid, "stagiaire")
        trend = get_conn_trend(conn, cids, [uid], f["datefrom"], f["dateto"])

        kpis = [
            {"label": "Modules assignés", "value": str(len(courses)), "sub": f"Terminés: {completed_cnt}", "accent": "primary"},
            {"label": "Avancement moyen", "value": f"{avg_p}%", "sub": f"{completed_cnt}/{len(courses)} achevés", "accent": "success" if avg_p >= 75 else "warning"},
            {"label": "Note moyenne eNote (Min/Max)", "value": f"{avg_g} / 20", "sub": f"Source: eNote | Min: {round(qs['mn'] or 0, 1)} | Max: {round(qs['mx'] or 0, 1)}", "accent": "success" if avg_g >= 10 else "danger"},
            {"label": "Moyenne du groupe", "value": f"{grp_g} / 20", "sub": f"{'+' if avg_g >= grp_g else ''}{round(avg_g - grp_g, 2)} pts vs groupe", "accent": "info"},
            {"label": "Temps sur la plateforme", "value": format_duration(tot_sec), "sub": f"Moy./session: {format_duration(avg_sess)}", "accent": "primary"},
            {"label": "Consultation supports", "value": f"{cons_all}%", "sub": f"Vidéos {cons_vid}% | PDF {cons_pdf}% | Exo {cons_exo}% | Quiz {cons_quiz}%", "accent": "info"},
            {"label": "Mes réclamations", "value": f"{tks['total']} ({tks['resolved_rate']}% résolus)", "sub": f"Ouverts: {tks['open']} | En cours: {tks['in_progress']}", "accent": "warning" if tks["open"] else "success"},
        ]
        cols = [
            {"key": "entity", "label": "Module"},
            {"key": "progress", "label": "Avancement (%)"},
            {"key": "grade", "label": "Ma Note eNote (/20)"},
            {"key": "group_grade", "label": "Moy. Groupe (/20)"},
            {"key": "time_spent", "label": "Temps passé"},
            {"key": "status_label", "label": "Statut"},
        ]
        # Badges & Academic Record (Dossier academique eNote)
        badges = [
            {"name": r["name"], "desc": r["description"], "type": r["badge_type"], "icon": r["icon"],
             "issued": datetime.datetime.fromtimestamp(r["dateissued"]).strftime("%d/%m/%Y")}
            for r in conn.execute(
                """SELECT b.name, b.description, b.badge_type, b.icon, bi.dateissued
                   FROM mdl_badge_issued bi JOIN mdl_badge b ON b.id = bi.badgeid
                   WHERE bi.userid = ? ORDER BY bi.dateissued DESC""",
                (uid,),
            ).fetchall()
        ]
        academic_record = []
        for er in conn.execute(
            f"""SELECT eg.enote_matricule, eg.module_code, eg.note_cc, eg.note_efm, eg.note_finale,
                       eg.session_exam, c.fullname
                FROM mdl_local_ofppt_enote_grades eg
                JOIN mdl_course c ON c.id = eg.courseid
                WHERE eg.userid = ? AND eg.courseid IN ({q_in(cids)})
                ORDER BY eg.timesynced DESC""",
            [uid] + cids,
        ).fetchall():
            nf = er["note_finale"]
            mention = "Très Bien" if nf >= 16 else ("Bien" if nf >= 14 else ("Assez Bien" if nf >= 12 else ("Passable" if nf >= 10 else "Ajourné")))
            academic_record.append({
                "matricule": er["enote_matricule"],
                "module": er["fullname"],
                "note_cc": er["note_cc"],
                "note_efm": er["note_efm"],
                "note_finale": nf,
                "session": er["session_exam"],
                "mention": mention,
            })

        # Keep chart synchronized with status filter when selected
        visible_rows = [r for r in rows if (not f["status"] or r["status"] == f["status"])]
        labels = [r["entity"][:26] for r in visible_rows]
        ugrades = [round(r["grade"], 1) if r["grade"] is not None else 0 for r in visible_rows]
        ggrades = [round(r["group_grade"], 1) if r["group_grade"] is not None else 0 for r in visible_rows]
        dist = [sum(1 for r in visible_rows if r["status"] == "acheve"), sum(1 for r in visible_rows if r["status"] in ("en_cours", "en_difficulte")), sum(1 for r in visible_rows if r["status"] == "non_commence")]
        return {
            "kpis": kpis,
            "badges": badges,
            "academic_record": academic_record,
            "charts": {
                "comparison": {"title": "Mes notes vs Moyenne du groupe (/20)", "labels": labels, "datasets": [{"label": "Ma note", "data": ugrades, "backgroundColor": "#003366"}, {"label": "Moy. groupe", "data": ggrades, "backgroundColor": "#007a3d"}]},
                "connections": {"title": "Évolution de mes connexions", "labels": trend["labels"], "datasets": [{"label": "Sessions", "data": trend["values"], "borderColor": "#003366", "backgroundColor": "rgba(0,51,102,0.12)"}]},
                "completion": {"title": "Répartition des modules", "labels": ["Achevés", "En cours", "Non commencés"], "data": dist},
            },
            "table": finalize_table(cols, rows, f, paginate),
        }

    # ---------------- PROFIL 2: FORMATEUR ----------------
    if p == "formateur":
        students = get_role_users(conn, cids, "student", f["studentid"], f["groupid"])
        active = get_active_users(conn, cids, students, f["datefrom"], f["dateto"])
        cohort = get_cohort_metrics(conn, cids, students)
        att = get_attendance(conn, cids, students, f["datefrom"], f["dateto"])
        tks = get_tickets(conn, cids, scope["allowed_efpids"], f["datefrom"], f["dateto"], f["trainerid"], "formateur")
        conn_rate = round((len(active) / len(students)) * 100.0, 1) if students else 0.0

        # Detailed rows per student/group/module
        rows = []
        if students:
            gwhere = " AND g.id = ?" if f["groupid"] else ""
            params = cids + students + ([f["groupid"]] if f["groupid"] else [])
            srows = conn.execute(
                f"""SELECT u.id AS uid, u.firstname, u.lastname, c.id AS cid, c.fullname AS cname, MAX(g.name) AS gname
                    FROM mdl_user u
                    JOIN mdl_user_enrolments ue ON ue.userid = u.id
                    JOIN mdl_enrol e ON e.id = ue.enrolid AND e.courseid IN ({q_in(cids)})
                    JOIN mdl_course c ON c.id = e.courseid
                    LEFT JOIN mdl_groups_members gm ON gm.userid = u.id
                    LEFT JOIN mdl_groups g ON g.id = gm.groupid AND g.courseid = c.id
                    WHERE u.id IN ({q_in(students)}) {gwhere}
                    GROUP BY u.id, c.id ORDER BY u.lastname ASC, c.fullname ASC""",
                params,
            ).fetchall()
            for r in srows:
                pr = conn.execute(
                    """SELECT COUNT(cm.id) AS t, SUM(CASE WHEN cmc.completionstate IN (1,2) THEN 1 ELSE 0 END) AS d
                       FROM mdl_course_modules cm LEFT JOIN mdl_course_modules_completion cmc ON cmc.coursemoduleid = cm.id AND cmc.userid = ?
                       WHERE cm.course = ?""",
                    (r["uid"], r["cid"]),
                ).fetchone()
                prog = round((pr["d"] / pr["t"]) * 100.0, 1) if pr["t"] else 0.0
                er = conn.execute(
                    "SELECT note_cc, note_efm, note_finale FROM mdl_local_ofppt_enote_grades WHERE courseid = ? AND userid = ?",
                    (r["cid"], r["uid"]),
                ).fetchone()
                note_cc = er["note_cc"] if er else None
                note_efm = er["note_efm"] if er else None
                ug = er["note_finale"] if er else None
                dur = conn.execute(
                    """SELECT COALESCE(SUM(duration_seconds), 0) AS d FROM mdl_local_ofppt_sessions
                       WHERE userid = ? AND courseid = ? AND session_start >= ? AND session_start <= ?""",
                    (r["uid"], r["cid"], f["datefrom"], f["dateto"]),
                ).fetchone()["d"]
                st, st_lbl, badge = classify_progress(prog, ug)
                rows.append({
                    "entity": f"{r['firstname']} {r['lastname']}",
                    "groupe": r["gname"] or "-",
                    "module": r["cname"],
                    "progress": prog,
                    "note_cc": round(note_cc, 2) if note_cc is not None else None,
                    "note_efm": round(note_efm, 2) if note_efm is not None else None,
                    "grade": round(ug, 2) if ug is not None else None,
                    "time_spent": format_duration(dur),
                    "time_seconds": dur,
                    "status": st,
                    "status_label": st_lbl,
                    "badge_class": badge,
                })

        at_risk = []
        for r in rows:
            reasons = []
            if r["progress"] < 30.0:
                reasons.append("Progression < 30%")
            if r["note_cc"] is not None and r["note_cc"] < 10.0:
                reasons.append(f"CC eNote < 10 ({r['note_cc']}/20)")
            if r["time_seconds"] == 0:
                reasons.append("Aucune connexion")
            if reasons:
                at_risk.append({"student": r["entity"], "groupe": r["groupe"], "module": r["module"], "reasons": " · ".join(reasons)})

        # Group bar chart
        grps = conn.execute(
            f"SELECT id, name, courseid FROM mdl_groups WHERE courseid IN ({q_in(cids)}) ORDER BY name ASC LIMIT 12",
            cids,
        ).fetchall()
        g_labels, g_prog, g_succ = [], [], []
        for g in grps:
            mems = get_role_users(conn, [g["courseid"]], "student", 0, g["id"])
            cm = get_cohort_metrics(conn, [g["courseid"]], mems)
            g_labels.append(g["name"])
            g_prog.append(cm["avg_progress"])
            g_succ.append(cm["success_rate"])
        trend = get_conn_trend(conn, cids, students, f["datefrom"], f["dateto"])
        dist = [sum(1 for r in rows if r["status"] == "acheve"), sum(1 for r in rows if r["status"] in ("en_cours", "en_difficulte")), sum(1 for r in rows if r["status"] == "non_commence")]

        asub = conn.execute(
            f"""SELECT COUNT(id) AS sub, SUM(CASE WHEN graded = 1 THEN 1 ELSE 0 END) AS grd
                FROM mdl_assign_submission
                WHERE courseid IN ({q_in(cids)})""" + (f" AND userid IN ({q_in(students)})" if students else ""),
            cids + (students if students else []),
        ).fetchone()
        sub_cnt = asub["sub"] or 0
        grd_cnt = asub["grd"] or 0
        pend_cnt = max(0, sub_cnt - grd_cnt)

        kpis = [
            {"label": "Stagiaires actifs / inscrits", "value": f"{len(active)} / {len(students)}", "sub": f"Taux d'activité: {conn_rate}%", "accent": "success" if conn_rate >= 70 else "warning"},
            {"label": "Avancement moyen groupes", "value": f"{cohort['avg_progress']}%", "sub": f"Achèvement complet: {cohort['completion_rate']}%", "accent": "info"},
            {"label": "Taux d'assiduité plateforme", "value": f"{att}%", "sub": "Présence régulière sur la période", "accent": "success" if att >= 75 else "warning"},
            {"label": "Taux de réussite moyen", "value": f"{cohort['success_rate']}%", "sub": f"Note moy. eNote: {cohort['avg_grade']}/20", "accent": "success" if cohort["success_rate"] >= 70 else "danger"},
            {"label": "Devoirs soumis / à corriger", "value": f"{sub_cnt} / {pend_cnt}", "sub": f"Corrigés: {grd_cnt} | Carnet de notes LMS", "accent": "warning" if pend_cnt else "success"},
            {"label": "Réclamations formateurs", "value": f"{tks['total']} ({tks['open']} ouverts)", "sub": f"Résolus: {tks['resolved_rate']}%", "accent": "warning" if tks["open"] else "success"},
        ]
        cols = [
            {"key": "entity", "label": "Stagiaire"},
            {"key": "groupe", "label": "Groupe"},
            {"key": "module", "label": "Module"},
            {"key": "progress", "label": "Avancement (%)"},
            {"key": "note_cc", "label": "CC (/20)"},
            {"key": "note_efm", "label": "EFM (/20)"},
            {"key": "grade", "label": "Finale eNote"},
            {"key": "time_spent", "label": "Temps plateforme"},
            {"key": "status_label", "label": "Statut"},
        ]
        return {
            "kpis": kpis,
            "at_risk_students": at_risk[:15],
            "charts": {
                "comparison": {"title": "Avancement & Réussite par groupe (%)", "labels": g_labels, "datasets": [{"label": "Avancement (%)", "data": g_prog, "backgroundColor": "#003366"}, {"label": "Réussite (%)", "data": g_succ, "backgroundColor": "#007a3d"}]},
                "connections": {"title": "Évolution des connexions stagiaires", "labels": trend["labels"], "datasets": [{"label": "Connexions", "data": trend["values"], "borderColor": "#007a3d", "backgroundColor": "rgba(0,122,61,0.12)"}]},
                "completion": {"title": "Répartition de l'achèvement", "labels": ["Achevés", "En cours", "Non commencés"], "data": dist},
            },
            "table": finalize_table(cols, rows, f, paginate),
        }

    # ---------------- PROFIL 3: MANAGEMENT NIVEAU 1 (EFP) ----------------
    if p == "mgmt1":
        students = get_role_users(conn, cids, "student", f["studentid"], f["groupid"])
        trainers = get_role_users(conn, cids, "editingteacher", f["trainerid"])
        act_s = get_active_users(conn, cids, students, f["datefrom"], f["dateto"])
        act_t = get_active_users(conn, cids, trainers, f["datefrom"], f["dateto"])
        s_conn = round((len(act_s) / len(students)) * 100.0, 1) if students else 0.0
        t_conn = round((len(act_t) / len(trainers)) * 100.0, 1) if trainers else 0.0
        cohort = get_cohort_metrics(conn, cids, students)
        att = get_attendance(conn, cids, students, f["datefrom"], f["dateto"])
        pidx = perf_index(s_conn, cohort["avg_progress"], cohort["success_rate"], att)
        tks = get_tickets(conn, cids, scope["allowed_efpids"], f["datefrom"], f["dateto"])
        inc_rate = round((tks["total"] / len(students)) * 100.0, 1) if students else 0.0

        # Pedagogical resources
        r_where, r_params = ["1=1"], []
        if f["secteurid"]:
            r_where.append("secteur_id = ?")
            r_params.append(f["secteurid"])
        if f["filiereid"]:
            r_where.append("filiere_id = ?")
            r_params.append(f["filiereid"])
        res_row = conn.execute(
            f"""SELECT COUNT(id) AS tot,
                       SUM(CASE WHEN doc_type = 'programme_formation' THEN 1 ELSE 0 END) AS progs,
                       SUM(CASE WHEN doc_type = 'guide_structurant' THEN 1 ELSE 0 END) AS guides
                FROM mdl_local_ofppt_referentiels WHERE {' AND '.join(r_where)}""",
            r_params,
        ).fetchone()

        # Table per module
        rows = []
        for c in conn.execute(f"SELECT id, fullname FROM mdl_course WHERE id IN ({q_in(cids)}) ORDER BY fullname ASC", cids).fetchall():
            stus = get_role_users(conn, [c["id"]], "student")
            acts = get_active_users(conn, [c["id"]], stus, f["datefrom"], f["dateto"])
            cm = get_cohort_metrics(conn, [c["id"]], stus)
            cr = round((len(acts) / len(stus)) * 100.0, 1) if stus else 0.0
            sc = perf_index(cr, cm["avg_progress"], cm["success_rate"], cr)
            diag = classify_perf(sc)
            rows.append({
                "entity": c["fullname"],
                "enrolled": len(stus),
                "active": len(acts),
                "progress": cm["avg_progress"],
                "completion": cm["completion_rate"],
                "success": cm["success_rate"],
                "status": diag["status"],
                "status_label": diag["label"],
                "badge_class": diag["badge"],
            })

        # Trainer chart
        t_labels, t_prog, t_succ = [], [], []
        for tid in trainers[:12]:
            u = conn.execute("SELECT firstname, lastname FROM mdl_user WHERE id = ?", (tid,)).fetchone()
            tcids = [
                r["cid"]
                for r in conn.execute(
                    f"""SELECT DISTINCT ctx.instanceid AS cid FROM mdl_role_assignments ra
                        JOIN mdl_context ctx ON ctx.id = ra.contextid AND ctx.contextlevel = 50
                        WHERE ra.userid = ? AND ctx.instanceid IN ({q_in(cids)})""",
                    [tid] + cids,
                ).fetchall()
            ]
            tstus = get_role_users(conn, tcids, "student")
            tcm = get_cohort_metrics(conn, tcids, tstus)
            t_labels.append(f"{u['firstname']} {u['lastname']}")
            t_prog.append(tcm["avg_progress"])
            t_succ.append(tcm["success_rate"])
        trend = get_conn_trend(conn, cids, students + trainers, f["datefrom"], f["dateto"])

        kpis = [
            {"label": "Indice de performance EFP", "value": f"{pidx} / 100", "sub": "25% Conn + 25% Prog + 30% Réuss + 20% Assid", "accent": "success" if pidx >= 75 else ("warning" if pidx >= 50 else "danger")},
            {"label": "Stagiaires actifs / inscrits", "value": f"{len(act_s)} / {len(students)}", "sub": f"Taux connexion stagiaires: {s_conn}%", "accent": "primary"},
            {"label": "Taux connexion formateurs", "value": f"{t_conn}%", "sub": f"{len(act_t)} / {len(trainers)} formateurs actifs", "accent": "success" if t_conn >= 75 else "warning"},
            {"label": "Avancement & Achèvement", "value": f"{cohort['avg_progress']}%", "sub": f"Achèvement complet: {cohort['completion_rate']}%", "accent": "info"},
            {"label": "Taux de réussite", "value": f"{cohort['success_rate']}%", "sub": f"Note moy.: {cohort['avg_grade']}/20 | Assiduité: {att}%", "accent": "success" if cohort["success_rate"] >= 70 else "danger"},
            {"label": "Ressources pédagogiques", "value": str(res_row["tot"] or 0), "sub": f"Programmes: {res_row['progs'] or 0} | Guides: {res_row['guides'] or 0}", "accent": "info"},
            {"label": "Taux d'incidents / anomalies", "value": f"{inc_rate}% ({tks['total']})", "sub": f"Tech: {tks['technique']} | Péda: {tks['pedagogique']}", "accent": "danger" if tks["critical"] else "warning"},
        ]
        cols = [
            {"key": "entity", "label": "Module / Filière"},
            {"key": "enrolled", "label": "Inscrits"},
            {"key": "active", "label": "Actifs"},
            {"key": "progress", "label": "Avancement (%)"},
            {"key": "completion", "label": "Achèvement (%)"},
            {"key": "success", "label": "Réussite (%)"},
            {"key": "status_label", "label": "Performance"},
        ]
        return {
            "kpis": kpis,
            "charts": {
                "comparison": {"title": "Progression & Réussite des groupes par formateur (%)", "labels": t_labels, "datasets": [{"label": "Progression (%)", "data": t_prog, "backgroundColor": "#003366"}, {"label": "Réussite (%)", "data": t_succ, "backgroundColor": "#007a3d"}]},
                "connections": {"title": "Évolution des connexions EFP", "labels": trend["labels"], "datasets": [{"label": "Connexions", "data": trend["values"], "borderColor": "#003366", "backgroundColor": "rgba(0,51,102,0.12)"}]},
                "completion": {"title": "Indice de performance EFP", "labels": ["Score atteint", "Marge restante"], "data": [pidx, round(max(0.0, 100.0 - pidx), 1)]},
            },
            "table": finalize_table(cols, rows, f, paginate),
        }

    # ---------------- PROFIL 4 (MGMT 2 - DR) & PROFIL 5 (MGMT 3 - NATIONAL) ----------------
    students = get_role_users(conn, cids, "student", f["studentid"], f["groupid"])
    trainers = get_role_users(conn, cids, "editingteacher", f["trainerid"])
    act_s = get_active_users(conn, cids, students, f["datefrom"], f["dateto"])
    act_t = get_active_users(conn, cids, trainers, f["datefrom"], f["dateto"])
    cohort = get_cohort_metrics(conn, cids, students)
    meta = get_meta_stats(conn, cids, f["datefrom"], f["dateto"])
    tks = get_tickets(conn, cids, scope["allowed_efpids"] if p == "mgmt2" else [], f["datefrom"], f["dateto"])

    # Popular courses (Top 6 most active) for Mgmt 2 / Mgmt 3
    popular_courses = [
        {
            "course": r["fullname"],
            "sessions": r["sessions"],
            "learners": r["learners"],
            "duration": format_duration(r["dur"]),
        }
        for r in conn.execute(
            f"""SELECT c.fullname, COUNT(s.id) AS sessions, COUNT(DISTINCT s.userid) AS learners,
                       COALESCE(SUM(s.duration_seconds), 0) AS dur
                FROM mdl_course c
                LEFT JOIN mdl_local_ofppt_sessions s ON s.courseid = c.id AND s.session_start >= ? AND s.session_start <= ?
                WHERE c.id IN ({q_in(cids)})
                GROUP BY c.id ORDER BY sessions DESC, learners DESC LIMIT 6""",
            [f["datefrom"], f["dateto"]] + cids,
        ).fetchall()
    ]

    compareby = f.get("compareby", "")
    rows, c_labels, c_prog, c_succ, c_use = [], [], [], [], []
    perf_cnt, diff_cnt = 0, 0

    if p == "mgmt3" and compareby in ("secteur", "filiere"):
        target_depth = 3 if compareby == "secteur" else 4
        by_label: dict[str, list[int]] = {}
        cat_name_map = {r["id"]: r["name"] for r in conn.execute("SELECT id, name FROM mdl_course_categories WHERE depth = ?", (target_depth,)).fetchall()}
        for cr_row in conn.execute(
            f"""SELECT c.id AS cid, cc.path FROM mdl_course c
                JOIN mdl_course_categories cc ON cc.id = c.category
                WHERE c.id IN ({q_in(cids)})""",
            cids,
        ).fetchall():
            parts = [int(x) for x in cr_row["path"].split("/") if x]
            if len(parts) >= target_depth:
                lbl = cat_name_map.get(parts[target_depth - 1])
                if lbl:
                    by_label.setdefault(lbl, []).append(cr_row["cid"])
        for lbl in sorted(by_label.keys()):
            ccids = by_label[lbl]
            stus = get_role_users(conn, ccids, "student")
            acts = get_active_users(conn, ccids, stus, f["datefrom"], f["dateto"])
            cm = get_cohort_metrics(conn, ccids, stus)
            att = get_attendance(conn, ccids, stus, f["datefrom"], f["dateto"])
            mt = get_meta_stats(conn, ccids, f["datefrom"], f["dateto"])
            cr = round((len(acts) / len(stus)) * 100.0, 1) if stus else 0.0
            sc = perf_index(cr, cm["avg_progress"], cm["success_rate"], att)
            diag = classify_perf(sc)
            rows.append({
                "entity": lbl, "enrolled": len(stus), "active": len(acts), "conn_rate": cr,
                "progress": cm["avg_progress"], "completion": cm["completion_rate"], "success": cm["success_rate"],
                "incomplete_modules": mt["incomplete"], "perf_index": sc,
                "status": diag["status"], "status_label": diag["label"], "badge_class": diag["badge"],
            })
            c_labels.append(lbl); c_prog.append(cm["avg_progress"]); c_succ.append(cm["success_rate"]); c_use.append(cr)
    else:
        compare_cats = scope["allowed_efpids"] if (p == "mgmt2" or f["drid"] > 0) else scope["allowed_drids"]
        if compare_cats:
            for cat in conn.execute(f"SELECT id, name FROM mdl_course_categories WHERE id IN ({q_in(compare_cats)}) ORDER BY name ASC", compare_cats).fetchall():
                ccids = get_courseids_under_categories(conn, [cat["id"]])
                stus = get_role_users(conn, ccids, "student")
                acts = get_active_users(conn, ccids, stus, f["datefrom"], f["dateto"])
                cm = get_cohort_metrics(conn, ccids, stus)
                att = get_attendance(conn, ccids, stus, f["datefrom"], f["dateto"])
                mt = get_meta_stats(conn, ccids, f["datefrom"], f["dateto"])
                cr = round((len(acts) / len(stus)) * 100.0, 1) if stus else 0.0
                sc = perf_index(cr, cm["avg_progress"], cm["success_rate"], att)
                diag = classify_perf(sc)
                if sc >= 75.0:
                    perf_cnt += 1
                elif sc < 50.0:
                    diff_cnt += 1
                rows.append({
                    "entity": cat["name"],
                    "enrolled": len(stus),
                    "active": len(acts),
                    "conn_rate": cr,
                    "progress": cm["avg_progress"],
                    "completion": cm["completion_rate"],
                    "success": cm["success_rate"],
                    "incomplete_modules": mt["incomplete"],
                    "perf_index": sc,
                    "status": diag["status"],
                    "status_label": diag["label"],
                    "badge_class": diag["badge"],
                })
                c_labels.append(cat["name"])
                c_prog.append(cm["avg_progress"])
                c_succ.append(cm["success_rate"])
                c_use.append(cr)

    trend = get_conn_trend(conn, cids, students + trainers, f["datefrom"], f["dateto"])

    if p == "mgmt2":
        kpis = [
            {"label": "Stagiaires & Formateurs actifs", "value": f"{len(act_s)} / {len(act_t)}", "sub": f"Sur {len(students)} stagiaires et {len(trainers)} formateurs", "accent": "primary"},
            {"label": "Progression globale DR", "value": f"{cohort['avg_progress']}%", "sub": f"Achèvement modules: {cohort['completion_rate']}%", "accent": "info"},
            {"label": "Taux de réussite DR", "value": f"{cohort['success_rate']}%", "sub": f"Note moyenne: {cohort['avg_grade']}/20", "accent": "success" if cohort["success_rate"] >= 70 else "warning"},
            {"label": "Modules incomplets", "value": f"{meta['incomplete']} / {meta['total']}", "sub": "Modules sans contenus complets", "accent": "danger" if meta["incomplete"] else "success"},
            {"label": "Anomalies (Tech / Péda)", "value": str(tks["total"]), "sub": f"Techniques: {tks['technique']} | Pédagogiques: {tks['pedagogique']}", "accent": "warning"},
            {"label": "Taux actualisation contenus", "value": f"{meta['renewal_rate']}%", "sub": f"{meta['renewed']} modules mis à jour", "accent": "info"},
            {"label": "EFP Performants vs Difficulté", "value": f"{perf_cnt} vs {diff_cnt}", "sub": "Performants (>=75%) vs En difficulté (<50%)", "accent": "danger" if diff_cnt else "success"},
        ]
        cols = [
            {"key": "entity", "label": "Complexe / CMC / EFP"},
            {"key": "enrolled", "label": "Inscrits"},
            {"key": "active", "label": "Actifs"},
            {"key": "progress", "label": "Progression (%)"},
            {"key": "completion", "label": "Achèvement (%)"},
            {"key": "success", "label": "Réussite (%)"},
            {"key": "incomplete_modules", "label": "Incomplets"},
            {"key": "perf_index", "label": "Indice Perf."},
            {"key": "status_label", "label": "Diagnostic"},
        ]
        return {
            "kpis": kpis,
            "popular_courses": popular_courses,
            "charts": {
                "comparison": {"title": "Comparaison des EFP — Progression & Réussite (%)", "labels": c_labels, "datasets": [{"label": "Progression (%)", "data": c_prog, "backgroundColor": "#003366"}, {"label": "Réussite (%)", "data": c_succ, "backgroundColor": "#007a3d"}]},
                "connections": {"title": "Évolution des connexions DR", "labels": trend["labels"], "datasets": [{"label": "Connexions DR", "data": trend["values"], "borderColor": "#003366", "backgroundColor": "rgba(0,51,102,0.12)"}]},
                "completion": {"title": "Diagnostic EFP", "labels": ["Performants", "À surveiller", "En difficulté"], "data": [perf_cnt, max(0, len(rows) - perf_cnt - diff_cnt), diff_cnt]},
            },
            "table": finalize_table(cols, rows, f, paginate),
        }

    # PROFIL 5: MGMT 3 (National)
    def avg_time(uids: list[int]) -> int:
        if not uids:
            return 0
        tot = conn.execute(
            f"""SELECT COALESCE(SUM(duration_seconds), 0) AS d FROM mdl_local_ofppt_sessions
                WHERE courseid IN ({q_in(cids)}) AND userid IN ({q_in(uids)})
                  AND session_start >= ? AND session_start <= ?""",
            cids + uids + [f["datefrom"], f["dateto"]],
        ).fetchone()["d"]
        return round(tot / len(uids))

    avg_st, avg_tr = avg_time(students), avg_time(trainers)
    crit_rate = round((tks["critical"] / tks["total"]) * 100.0, 1) if tks["total"] else 0.0
    fil_rows = conn.execute(
        f"""SELECT c.category, COUNT(c.id) AS t, SUM(CASE WHEN m.is_complete = 1 THEN 1 ELSE 0 END) AS comp
            FROM mdl_course c LEFT JOIN mdl_local_ofppt_course_meta m ON m.courseid = c.id
            WHERE c.id IN ({q_in(cids)}) GROUP BY c.category""",
        cids,
    ).fetchall()
    fil_comp = sum(1 for r in fil_rows if r["t"] > 0 and r["t"] == (r["comp"] or 0))
    fil_incomp = len(fil_rows) - fil_comp
    refs_pub = conn.execute(
        "SELECT COUNT(id) AS c FROM mdl_local_ofppt_referentiels WHERE timepublished >= ? AND timepublished <= ?",
        (f["datefrom"], f["dateto"]),
    ).fetchone()["c"]

    kpis = [
        {"label": "Temps moy. (Stag / Form)", "value": f"{format_duration(avg_st)} / {format_duration(avg_tr)}", "sub": "Temps moyen de connexion sur la période", "accent": "primary"},
        {"label": "Progression & Réussite Nat.", "value": f"{cohort['avg_progress']}%", "sub": f"Réussite nationale: {cohort['success_rate']}%", "accent": "success"},
        {"label": "Taux incidents critiques", "value": f"{crit_rate}% ({tks['critical']})", "sub": f"Total anomalies: {tks['total']}", "accent": "danger" if tks["critical"] else "success"},
        {"label": "Modules disponibles", "value": str(len(cids)), "sub": f"Complets: {meta['complete']} | Incomplets: {meta['incomplete']}", "accent": "info"},
        {"label": "Filières complètes vs incomp.", "value": f"{fil_comp} vs {fil_incomp}", "sub": "Couverture pédagogique nationale", "accent": "warning" if fil_incomp else "success"},
        {"label": "Actualisation contenus", "value": f"{meta['renewal_rate']}%", "sub": f"{meta['renewed']} modules actualisés", "accent": "info"},
        {"label": "Guides & Référentiels publiés", "value": str(refs_pub), "sub": "Documents publiés sur la période", "accent": "primary"},
    ]
    ent_lbl = "Secteur" if compareby == "secteur" else ("Filière" if compareby == "filiere" else ("Complexe / EFP" if f["drid"] else "Direction Régionale (DR)"))
    cols = [
        {"key": "entity", "label": ent_lbl},
        {"key": "enrolled", "label": "Stagiaires"},
        {"key": "conn_rate", "label": "Utilisation (%)"},
        {"key": "progress", "label": "Progression (%)"},
        {"key": "completion", "label": "Achèvement (%)"},
        {"key": "success", "label": "Réussite (%)"},
        {"key": "incomplete_modules", "label": "Incomplets"},
        {"key": "perf_index", "label": "Indice Perf."},
        {"key": "status_label", "label": "Statut"},
    ]
    return {
        "kpis": kpis,
        "popular_courses": popular_courses,
        "charts": {
            "comparison": {"title": f"Comparaison par {ent_lbl} — Progression, Réussite & Utilisation (%)", "labels": c_labels, "datasets": [{"label": "Progression (%)", "data": c_prog, "backgroundColor": "#003366"}, {"label": "Réussite (%)", "data": c_succ, "backgroundColor": "#007a3d"}, {"label": "Utilisation (%)", "data": c_use, "backgroundColor": "#c89d28"}]},
            "connections": {"title": "Évolution nationale des connexions", "labels": trend["labels"], "datasets": [{"label": "Sessions nationales", "data": trend["values"], "borderColor": "#003366", "backgroundColor": "rgba(0,51,102,0.12)"}]},
            "completion": {"title": "Filières complètes vs incomplètes", "labels": ["Complètes", "Incomplètes"], "data": [fil_comp, fil_incomp]},
        },
        "table": finalize_table(cols, rows, f, paginate),
    }


def build_xlsx_bytes(profile_label: str, kpis: list[dict], columns: list[dict], rows: list[dict]) -> bytes:
    """Generates a valid 2-sheet .xlsx (OOXML) workbook using only Python stdlib zipfile."""
    def col_ref(idx: int) -> str:
        s = ""
        while idx > 0:
            idx, rem = divmod(idx - 1, 26)
            s = chr(65 + rem) + s
        return s

    def sheet_xml(matrix: list[list]) -> str:
        out = ['<?xml version="1.0" encoding="UTF-8" standalone="yes"?>']
        out.append('<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>')
        for r_idx, row in enumerate(matrix, start=1):
            out.append(f'<row r="{r_idx}">')
            for c_idx, val in enumerate(row, start=1):
                ref = f"{col_ref(c_idx)}{r_idx}"
                if isinstance(val, (int, float)) and not isinstance(val, bool):
                    out.append(f'<c r="{ref}"><v>{val}</v></c>')
                else:
                    txt = xml_escape("-" if val is None else str(val))
                    out.append(f'<c r="{ref}" t="inlineStr"><is><t>{txt}</t></is></c>')
            out.append("</row>")
        out.append("</sheetData></worksheet>")
        return "".join(out)

    now_str = datetime.datetime.now().strftime("%d/%m/%Y %H:%M")
    s1_matrix = [
        ["OFPPT — Office de la Formation Professionnelle et de la Promotion du Travail"],
        [f"Rapport de Pilotage — {profile_label}"],
        ["Date d'édition", now_str],
        [],
        ["Indicateur", "Valeur", "Détail / Périmètre"],
    ] + [[k["label"], k["value"], k.get("sub", "")] for k in kpis]

    s2_matrix = [[c["label"] for c in columns]] + [
        [r.get(c["key"], "-") for c in columns] for r in rows
    ]

    buf = io.BytesIO()
    with zipfile.ZipFile(buf, "w", zipfile.ZIP_DEFLATED) as zf:
        zf.writestr(
            "[Content_Types].xml",
            '<?xml version="1.0" encoding="UTF-8"?>'
            '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            '<Default Extension="xml" ContentType="application/xml"/>'
            '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            '<Override PartName="/xl/worksheets/sheet2.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            "</Types>",
        )
        zf.writestr(
            "_rels/.rels",
            '<?xml version="1.0" encoding="UTF-8"?>'
            '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            "</Relationships>",
        )
        zf.writestr(
            "xl/workbook.xml",
            '<?xml version="1.0" encoding="UTF-8"?>'
            '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
            'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            '<sheets>'
            '<sheet name="Synthese KPI" sheetId="1" r:id="rId1"/>'
            '<sheet name="Donnees Detaillees" sheetId="2" r:id="rId2"/>'
            '</sheets></workbook>',
        )
        zf.writestr(
            "xl/_rels/workbook.xml.rels",
            '<?xml version="1.0" encoding="UTF-8"?>'
            '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet2.xml"/>'
            "</Relationships>",
        )
        zf.writestr("xl/worksheets/sheet1.xml", sheet_xml(s1_matrix))
        zf.writestr("xl/worksheets/sheet2.xml", sheet_xml(s2_matrix))
    return buf.getvalue()


class SandboxHandler(BaseHTTPRequestHandler):
    def send_json(self, data: dict, status: int = 200, extra_headers: list[tuple[str, str]] | None = None) -> None:
        raw = json.dumps(data, ensure_ascii=False).encode("utf-8")
        self.send_response(status)
        self.send_header("Content-Type", "application/json; charset=utf-8")
        self.send_header("X-Content-Type-Options", "nosniff")
        self.send_header("Cache-Control", "no-store, private")
        if extra_headers:
            for k, v in extra_headers:
                self.send_header(k, v)
        self.send_header("Content-Length", str(len(raw)))
        self.end_headers()
        self.wfile.write(raw)

    def get_session(self) -> dict | None:
        raw_cookie = self.headers.get("Cookie", "")
        if not raw_cookie:
            return None
        jar = cookies.SimpleCookie()
        jar.load(raw_cookie)
        morsel = jar.get(SESSION_COOKIE_NAME)
        if not morsel:
            return None
        sess = SESSIONS.get(morsel.value)
        if not sess:
            return None
        if sess["expires"] < time.time():
            SESSIONS.pop(morsel.value, None)
            return None
        return sess

    def do_POST(self) -> None:
        parsed = urllib.parse.urlparse(self.path)
        length = int(self.headers.get("Content-Length", "0") or 0)
        body = self.rfile.read(length) if length > 0 else b"{}"
        try:
            payload = json.loads(body.decode("utf-8"))
        except Exception:
            payload = {}

        if parsed.path == "/api/logout":
            raw_cookie = self.headers.get("Cookie", "")
            jar = cookies.SimpleCookie()
            jar.load(raw_cookie)
            if SESSION_COOKIE_NAME in jar:
                SESSIONS.pop(jar[SESSION_COOKIE_NAME].value, None)
            self.send_json(
                {"ok": True},
                extra_headers=[("Set-Cookie", f"{SESSION_COOKIE_NAME}=; Path=/; HttpOnly; SameSite=Lax; Max-Age=0")],
            )
            return

        if parsed.path == "/api/login":
            username = str(payload.get("username", "")).strip()
            password = str(payload.get("password", ""))
            conn = get_conn()
            try:
                user = conn.execute(
                    "SELECT id, username, password, firstname, lastname, email FROM mdl_user WHERE username = ? AND deleted = 0 AND suspended = 0",
                    (username,),
                ).fetchone()
                if not user or not verify_password(password, user["password"]):
                    conn.execute(
                        "INSERT INTO mdl_local_ofppt_auth_events (username, event_type, ip, timecreated) VALUES (?, 'login_failed', ?, ?)",
                        (username or "empty", self.client_address[0], int(time.time())),
                    )
                    conn.commit()
                    self.send_json({"error": "Identifiant ou mot de passe incorrect."}, status=401)
                    return
                conn.execute(
                    "INSERT INTO mdl_local_ofppt_auth_events (username, event_type, ip, timecreated) VALUES (?, 'login_success', ?, ?)",
                    (user["username"], self.client_address[0], int(time.time())),
                )
                conn.commit()
                profiles = resolve_user_profiles(conn, user["id"])
                if not profiles:
                    self.send_json({"error": "Aucun profil OFPPT autorisé pour ce compte."}, status=403)
                    return
                token = secrets.token_urlsafe(32)
                sess = {
                    "userid": user["id"],
                    "username": user["username"],
                    "fullname": f"{user['firstname']} {user['lastname']}",
                    "email": user["email"],
                    "profile": profiles[0],
                    "available_profiles": profiles,
                    "expires": time.time() + SESSION_TTL,
                }
                SESSIONS[token] = sess
                cookie_hdr = f"{SESSION_COOKIE_NAME}={token}; Path=/; HttpOnly; SameSite=Lax; Max-Age={SESSION_TTL}"
                self.send_json(
                    {
                        "authenticated": True,
                        "user": {
                            "userid": sess["userid"],
                            "username": sess["username"],
                            "fullname": sess["fullname"],
                            "profile": sess["profile"],
                            "profilelabel": PROFILE_LABELS.get(sess["profile"], sess["profile"]),
                            "available_profiles": [
                                {"value": p, "label": PROFILE_LABELS.get(p, p)} for p in profiles
                            ],
                        },
                    },
                    extra_headers=[("Set-Cookie", cookie_hdr)],
                )
            finally:
                conn.close()
            return

        if parsed.path == "/api/tickets":
            sess = self.get_session()
            if not sess:
                self.send_json({"error": "Authentification requise."}, status=401)
                return
            conn = get_conn()
            try:
                scope = enforce_scope(conn, sess["userid"], sess["profile"], {})
                cid = int(payload.get("courseid", 0) or 0)
                cat = str(payload.get("category", "technique"))
                sev = str(payload.get("severity", "mineure"))
                desc = str(payload.get("description", "")).strip()
                if not desc:
                    self.send_json({"error": "Description requise."}, status=400)
                    return
                efpid = scope["allowed_efpids"][0] if scope["allowed_efpids"] else 0
                rtype = "formateur" if sess["profile"] == "formateur" else "stagiaire"
                cur = conn.cursor()
                cur.execute(
                    """INSERT INTO mdl_local_ofppt_tickets
                       (userid, role_type, efp_id, courseid, category, severity, status, description, timecreated, timeresolved)
                       VALUES (?, ?, ?, ?, ?, ?, 'ouvert', ?, ?, 0)""",
                    (sess["userid"], rtype, efpid, cid, cat, sev, desc, int(time.time())),
                )
                conn.commit()
                self.send_json({"ok": True, "id": cur.lastrowid})
            finally:
                conn.close()
            return

        if parsed.path == "/api/tickets/status":
            sess = self.get_session()
            if not sess or sess["profile"] not in ("mgmt1", "mgmt2", "mgmt3"):
                self.send_json({"error": "Action réservée au management."}, status=403)
                return
            tid = int(payload.get("ticketid", 0) or 0)
            st = str(payload.get("status", ""))
            if st not in ("ouvert", "en_cours", "resolu"):
                self.send_json({"error": "Statut invalide."}, status=400)
                return
            conn = get_conn()
            try:
                tk = conn.execute("SELECT id, efp_id FROM mdl_local_ofppt_tickets WHERE id = ?", (tid,)).fetchone()
                if not tk:
                    self.send_json({"error": "Ticket introuvable."}, status=404)
                    return
                if sess["profile"] != "mgmt3":
                    scope = enforce_scope(conn, sess["userid"], sess["profile"], {})
                    if tk["efp_id"] not in scope["allowed_efpids"]:
                        self.send_json({"error": "Accès refusé : ticket hors de votre périmètre."}, status=403)
                        return
                t_res = int(time.time()) if st == "resolu" else 0
                conn.execute("UPDATE mdl_local_ofppt_tickets SET status = ?, timeresolved = ? WHERE id = ?", (st, t_res, tid))
                conn.commit()
                self.send_json({"ok": True})
            finally:
                conn.close()
            return

        if parsed.path == "/api/admin/users":
            sess = self.get_session()
            if not sess or "mgmt3" not in sess["available_profiles"]:
                self.send_json({"error": "Accès réservé à l'Administrateur Système (Mgmt 3)."}, status=403)
                return
            uname = str(payload.get("username", "")).strip().lower()
            fn = str(payload.get("firstname", "")).strip()
            ln = str(payload.get("lastname", "")).strip()
            email = str(payload.get("email", "")).strip() or f"{uname}@ofppt-edu.ma"
            pw = str(payload.get("password", "") or "Ofppt@2026")
            role_short = str(payload.get("role", "student")).strip()
            if not uname or not fn or not ln:
                self.send_json({"error": "Champs obligatoires manquants."}, status=400)
                return
            dk = hashlib.pbkdf2_hmac("sha256", pw.encode("utf-8"), b"ofppt_olms_2026", 100000).hex()
            pw_hash = f"pbkdf2_sha256$100000$ofppt_olms_2026${dk}"
            conn = get_conn()
            try:
                cur = conn.cursor()
                cur.execute(
                    "INSERT INTO mdl_user (username, password, firstname, lastname, email) VALUES (?, ?, ?, ?, ?)",
                    (uname, pw_hash, fn, ln, email),
                )
                new_uid = cur.lastrowid
                rrow = cur.execute("SELECT id FROM mdl_role WHERE shortname = ?", (role_short,)).fetchone()
                sctx = cur.execute("SELECT id FROM mdl_context WHERE contextlevel = 10 LIMIT 1").fetchone()
                if rrow and sctx:
                    cur.execute("INSERT INTO mdl_role_assignments (roleid, contextid, userid) VALUES (?, ?, ?)", (rrow["id"], sctx["id"], new_uid))
                cur.execute(
                    "INSERT INTO mdl_local_ofppt_auth_events (username, event_type, ip, timecreated) VALUES (?, 'user_created', ?, ?)",
                    (f"{sess['username']} -> {uname}", self.client_address[0], int(time.time())),
                )
                conn.commit()
                self.send_json({"ok": True, "userid": new_uid, "username": uname})
            except sqlite3.IntegrityError:
                self.send_json({"error": "Cet identifiant existe déjà."}, status=409)
            finally:
                conn.close()
            return

        self.send_json({"error": "Not found"}, status=404)

    def do_GET(self) -> None:
        parsed = urllib.parse.urlparse(self.path)
        qs = {k: v[0] for k, v in urllib.parse.parse_qs(parsed.query).items()}

        if parsed.path in ("/", "/index.html"):
            with open(INDEX_HTML, "rb") as fh:
                body = fh.read()
            self.send_response(200)
            self.send_header("Content-Type", "text/html; charset=utf-8")
            self.send_header("X-Content-Type-Options", "nosniff")
            self.send_header("Content-Length", str(len(body)))
            self.end_headers()
            self.wfile.write(body)
            return

        if parsed.path == "/styles.css":
            with open(CSS_PATH, "rb") as fh:
                body = fh.read()
            self.send_response(200)
            self.send_header("Content-Type", "text/css; charset=utf-8")
            self.send_header("X-Content-Type-Options", "nosniff")
            self.send_header("Content-Length", str(len(body)))
            self.end_headers()
            self.wfile.write(body)
            return

        if parsed.path in ("/assets/logo_dpa.png", "/assets/logo_ofppt.jpg"):
            fname = os.path.basename(parsed.path)
            fpath = os.path.join(BASE_DIR, "assets", fname)
            if os.path.isfile(fpath):
                with open(fpath, "rb") as fh:
                    body = fh.read()
                ctype = "image/png" if fname.endswith(".png") else "image/jpeg"
                self.send_response(200)
                self.send_header("Content-Type", ctype)
                self.send_header("X-Content-Type-Options", "nosniff")
                self.send_header("Cache-Control", "public, max-age=86400")
                self.send_header("Content-Length", str(len(body)))
                self.end_headers()
                self.wfile.write(body)
                return

        conn = get_conn()
        try:
            if parsed.path == "/api/accounts":
                self.send_json({"accounts": get_demo_accounts(conn), "demo_password_hint": "Ofppt@2026"})
                return

            if parsed.path == "/api/me":
                sess = self.get_session()
                if not sess:
                    self.send_json({"authenticated": False}, status=401)
                    return
                self.send_json({
                    "authenticated": True,
                    "user": {
                        "userid": sess["userid"],
                        "username": sess["username"],
                        "fullname": sess["fullname"],
                        "profile": sess["profile"],
                        "profilelabel": PROFILE_LABELS.get(sess["profile"], sess["profile"]),
                        "available_profiles": [
                            {"value": p, "label": PROFILE_LABELS.get(p, p)} for p in sess["available_profiles"]
                        ],
                    },
                })
                return

            # All data & export endpoints require an authenticated session!
            sess = self.get_session()
            if not sess:
                self.send_json({"error": "Authentification requise."}, status=401)
                return

            uid = sess["userid"]
            req_profile = qs.get("profile", sess["profile"])
            profile = req_profile if req_profile in sess["available_profiles"] else sess["profile"]

            if parsed.path == "/api/dashboard":
                scope = enforce_scope(conn, uid, profile, qs)
                payload = compute_payload(conn, scope, paginate=True)
                cascade = get_cascade_options(conn, scope)
                self.send_json({
                    "profile": scope["profile"],
                    "profilelabel": PROFILE_LABELS.get(scope["profile"], scope["profile"]),
                    "kpis": payload["kpis"],
                    "badges": payload.get("badges", []),
                    "academic_record": payload.get("academic_record", []),
                    "at_risk_students": payload.get("at_risk_students", []),
                    "popular_courses": payload.get("popular_courses", []),
                    "charts": payload["charts"],
                    "table": payload["table"],
                    "cascade": cascade,
                    "filters": scope["filters"],
                })
                return

            if parsed.path == "/api/tickets":
                scope = enforce_scope(conn, uid, profile, {})
                is_mgr = profile in ("mgmt1", "mgmt2", "mgmt3")
                where, params = ["1=1"], []
                if not is_mgr:
                    where.append("t.userid = ?")
                    params.append(uid)
                elif profile != "mgmt3" and scope["allowed_efpids"]:
                    where.append(f"t.efp_id IN ({q_in(scope['allowed_efpids'])})")
                    params.extend(scope["allowed_efpids"])
                rows = conn.execute(
                    f"""SELECT t.id, t.role_type, t.category, t.severity, t.status, t.description, t.timecreated,
                               u.firstname || ' ' || u.lastname AS author, COALESCE(c.fullname, 'Plateforme') AS module
                        FROM mdl_local_ofppt_tickets t
                        LEFT JOIN mdl_user u ON u.id = t.userid
                        LEFT JOIN mdl_course c ON c.id = t.courseid
                        WHERE {' AND '.join(where)} ORDER BY t.timecreated DESC LIMIT 50""",
                    params,
                ).fetchall()
                self.send_json({
                    "is_manager": is_mgr,
                    "tickets": [
                        {
                            "id": r["id"], "author": r["author"], "role_type": r["role_type"],
                            "module": r["module"], "category": r["category"], "severity": r["severity"],
                            "status": r["status"], "description": r["description"],
                            "date": datetime.datetime.fromtimestamp(r["timecreated"]).strftime("%d/%m/%Y"),
                        }
                        for r in rows
                    ],
                })
                return

            if parsed.path == "/api/system-health":
                if "mgmt3" not in sess["available_profiles"]:
                    self.send_json({"error": "Accès réservé à l'Administrateur Système."}, status=403)
                    return
                t0 = time.perf_counter()
                conn.execute("SELECT 1").fetchone()
                db_ms = round((time.perf_counter() - t0) * 1000.0, 2)
                since24h = int(time.time()) - 86400
                failed24 = conn.execute(
                    "SELECT COUNT(id) FROM mdl_local_ofppt_auth_events WHERE event_type = 'login_failed' AND timecreated >= ?",
                    (since24h,),
                ).fetchone()[0]
                tot_users = conn.execute("SELECT COUNT(id) FROM mdl_user WHERE deleted = 0").fetchone()[0]
                tot_enote = conn.execute("SELECT COUNT(id) FROM mdl_local_ofppt_enote_grades").fetchone()[0]
                logs = [
                    {
                        "time": datetime.datetime.fromtimestamp(r["timecreated"]).strftime("%d/%m/%Y %H:%M:%S"),
                        "user": r["username"],
                        "event": r["event_type"],
                        "ip": r["ip"],
                        "is_alert": r["event_type"] == "login_failed",
                    }
                    for r in conn.execute(
                        "SELECT username, event_type, ip, timecreated FROM mdl_local_ofppt_auth_events ORDER BY timecreated DESC LIMIT 20"
                    ).fetchall()
                ]
                self.send_json({
                    "stack": "Moodle 4.1.22 · PHP 8.1.2 · Ubuntu 22.04.5 LTS · Nginx 1.18",
                    "db_latency_ms": db_ms,
                    "active_sessions": len(SESSIONS),
                    "total_users": tot_users,
                    "enote_grades_synced": tot_enote,
                    "failed_logins_24h": failed24,
                    "security_status": "ALERTE" if failed24 >= 10 else ("VIGILANCE" if failed24 >= 3 else "NORMAL"),
                    "logs": logs,
                })
                return

            if parsed.path == "/api/db-summary":
                tables = [r["name"] for r in conn.execute("SELECT name FROM sqlite_master WHERE type='table' AND name LIKE 'mdl_%' ORDER BY name").fetchall()]
                info = []
                for t in tables:
                    cnt = conn.execute(f"SELECT COUNT(*) FROM {t}").fetchone()[0]
                    info.append({"table": t, "count": cnt})
                self.send_json({"db_path": DB_PATH, "tables": info})
                return

            if parsed.path == "/export":
                fmt = qs.get("format", "xlsx")
                scope = enforce_scope(conn, uid, profile, qs)
                payload = compute_payload(conn, scope, paginate=False)
                plabel = PROFILE_LABELS.get(scope["profile"], scope["profile"])

                if fmt == "xlsx":
                    data = build_xlsx_bytes(plabel, payload["kpis"], payload["table"]["columns"], payload["table"]["rows"])
                    fname = f"ofppt_dashboard_{scope['profile']}_{datetime.datetime.now().strftime('%Y%m%d_%H%M%S')}.xlsx"
                    self.send_response(200)
                    self.send_header("Content-Type", "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet")
                    self.send_header("Content-Disposition", f'attachment; filename="{fname}"')
                    self.send_header("X-Content-Type-Options", "nosniff")
                    self.send_header("Cache-Control", "no-store, private")
                    self.send_header("Content-Length", str(len(data)))
                    self.end_headers()
                    self.wfile.write(data)
                    return

                # Printable institutional PDF view (opens browser Save as PDF)
                now_str = datetime.datetime.now().strftime("%d/%m/%Y %H:%M")
                kpi_cards = "".join(
                    f"<div class='kpi'><div class='lbl'>{html.escape(k['label'])}</div>"
                    f"<div class='val'>{html.escape(k['value'])}</div>"
                    f"<div class='sub'>{html.escape(k.get('sub',''))}</div></div>"
                    for k in payload["kpis"]
                )
                cols = payload["table"]["columns"]
                th = "".join(f"<th>{html.escape(c['label'])}</th>" for c in cols)
                trs = "".join(
                    "<tr>" + "".join(f"<td>{html.escape('-' if r.get(c['key']) is None else str(r.get(c['key'])))}</td>" for c in cols) + "</tr>"
                    for r in payload["table"]["rows"]
                )
                doc = f"""<!doctype html><html lang="fr"><head><meta charset="utf-8">
                <title>Rapport OFPPT — {html.escape(plabel)}</title>
                <style>
                body{{font-family:Segoe UI,Arial,sans-serif;margin:20px;color:#222}}
                .hdr{{background:#003366;color:#fff;padding:14px 18px;border-bottom:4px solid #007a3d;display:flex;justify-content:space-between}}
                .kpis{{display:grid;grid-template-columns:repeat(4,1fr);gap:10px;margin:16px 0}}
                .kpi{{border:1px solid #dce4ee;border-left:4px solid #003366;padding:8px 10px}}
                .lbl{{font-size:11px;color:#5c6b7a;text-transform:uppercase}}.val{{font-size:18px;font-weight:700;color:#003366}}.sub{{font-size:11px;color:#666}}
                table{{width:100%;border-collapse:collapse;font-size:12px}}th,td{{border:1px solid #dce4ee;padding:6px 8px;text-align:left}}
                th{{background:#003366;color:#fff}}tr:nth-child(even){{background:#f4f7fa}}
                @media print{{.no-print{{display:none}}}}
                </style></head><body>
                <div class="no-print" style="margin-bottom:12px"><button onclick="window.print()" style="padding:8px 14px;background:#003366;color:#fff;border:none;border-radius:4px;cursor:pointer">Imprimer / Enregistrer en PDF</button></div>
                <div class="hdr"><div><strong>OFPPT — Office de la Formation Professionnelle et de la Promotion du Travail</strong><br>Rapport de Pilotage — {html.escape(plabel)}</div><div>Date d'édition : {now_str}</div></div>
                <div class="kpis">{kpi_cards}</div>
                <table><thead><tr>{th}</tr></thead><tbody>{trs}</tbody></table>
                <script>window.onload=function(){{setTimeout(function(){{window.print();}},300);}};</script>
                </body></html>""".encode("utf-8")
                self.send_response(200)
                self.send_header("Content-Type", "text/html; charset=utf-8")
                self.send_header("Content-Length", str(len(doc)))
                self.end_headers()
                self.wfile.write(doc)
                return

            self.send_response(404)
            self.end_headers()
        finally:
            conn.close()


if __name__ == "__main__":
    if not os.path.exists(DB_PATH):
        import init_moodle_db
        init_moodle_db.main()
    print(f"OFPPT Moodle Sandbox running at http://{HOST}:{PORT}/")
    ThreadingHTTPServer((HOST, PORT), SandboxHandler).serve_forever()
