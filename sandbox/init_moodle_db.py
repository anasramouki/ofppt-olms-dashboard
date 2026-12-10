#!/usr/bin/env python3
"""
Moodle 4.x + local_ofpptdashboard SQLite Sandbox Database Generator.

Creates an authentic Moodle-structured SQLite database (moodle_ofppt.db) containing:
- Core Moodle tables: mdl_course_categories, mdl_course, mdl_user, mdl_role,
  mdl_context, mdl_role_assignments, mdl_enrol, mdl_user_enrolments,
  mdl_groups, mdl_groups_members, mdl_modules, mdl_course_modules,
  mdl_course_modules_completion, mdl_grade_items, mdl_grade_grades,
  mdl_logstore_standard_log
- Custom local_ofpptdashboard tables: mdl_local_ofppt_sessions,
  mdl_local_ofppt_tickets, mdl_local_ofppt_referentiels, mdl_local_ofppt_course_meta

Populates realistic Moroccan OFPPT multi-level data across 3 DRs, 6 EFPs,
4 Secteurs, 8 Filieres, 16 Modules, 12 Formateurs, 60 Stagiaires, and Management users.
"""

import hashlib
import os
import random
import sqlite3
import time

DEFAULT_DEMO_PASSWORD = "Ofppt@2026"


def hash_password(password: str, salt: str = "ofppt_olms_2026") -> str:
    dk = hashlib.pbkdf2_hmac("sha256", password.encode("utf-8"), salt.encode("utf-8"), 100000)
    return f"pbkdf2_sha256$100000${salt}${dk.hex()}"

DB_PATH = os.path.join(os.path.dirname(os.path.abspath(__file__)), "moodle_ofppt.db")

CONTEXT_SYSTEM = 10
CONTEXT_COURSECAT = 40
CONTEXT_COURSE = 50
CONTEXT_MODULE = 70

INACTIVITY_TIMEOUT = 1800  # 30 minutes


def create_schema(conn: sqlite3.Connection) -> None:
    cur = conn.cursor()
    cur.executescript(
        """
        PRAGMA foreign_keys = OFF;

        DROP TABLE IF EXISTS mdl_course_categories;
        DROP TABLE IF EXISTS mdl_course;
        DROP TABLE IF EXISTS mdl_user;
        DROP TABLE IF EXISTS mdl_role;
        DROP TABLE IF EXISTS mdl_context;
        DROP TABLE IF EXISTS mdl_role_assignments;
        DROP TABLE IF EXISTS mdl_enrol;
        DROP TABLE IF EXISTS mdl_user_enrolments;
        DROP TABLE IF EXISTS mdl_groups;
        DROP TABLE IF EXISTS mdl_groups_members;
        DROP TABLE IF EXISTS mdl_modules;
        DROP TABLE IF EXISTS mdl_course_modules;
        DROP TABLE IF EXISTS mdl_course_modules_completion;
        DROP TABLE IF EXISTS mdl_grade_items;
        DROP TABLE IF EXISTS mdl_grade_grades;
        DROP TABLE IF EXISTS mdl_logstore_standard_log;
        DROP TABLE IF EXISTS mdl_local_ofppt_sessions;
        DROP TABLE IF EXISTS mdl_local_ofppt_tickets;
        DROP TABLE IF EXISTS mdl_local_ofppt_referentiels;
        DROP TABLE IF EXISTS mdl_local_ofppt_course_meta;
        DROP TABLE IF EXISTS mdl_local_ofppt_enote_grades;
        DROP TABLE IF EXISTS mdl_badge;
        DROP TABLE IF EXISTS mdl_badge_issued;
        DROP TABLE IF EXISTS mdl_assign_submission;
        DROP TABLE IF EXISTS mdl_local_ofppt_auth_events;

        CREATE TABLE mdl_course_categories (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL,
            parent INTEGER NOT NULL DEFAULT 0,
            sortorder INTEGER NOT NULL DEFAULT 0,
            depth INTEGER NOT NULL DEFAULT 1,
            path TEXT NOT NULL DEFAULT ''
        );

        CREATE TABLE mdl_course (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            category INTEGER NOT NULL DEFAULT 0,
            fullname TEXT NOT NULL,
            shortname TEXT NOT NULL,
            timemodified INTEGER NOT NULL DEFAULT 0
        );

        CREATE TABLE mdl_user (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            username TEXT NOT NULL UNIQUE,
            password TEXT NOT NULL DEFAULT '',
            firstname TEXT NOT NULL,
            lastname TEXT NOT NULL,
            email TEXT NOT NULL,
            deleted INTEGER NOT NULL DEFAULT 0,
            suspended INTEGER NOT NULL DEFAULT 0
        );

        CREATE TABLE mdl_role (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL,
            shortname TEXT NOT NULL UNIQUE,
            sortorder INTEGER NOT NULL DEFAULT 0
        );

        CREATE TABLE mdl_context (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            contextlevel INTEGER NOT NULL,
            instanceid INTEGER NOT NULL
        );

        CREATE TABLE mdl_role_assignments (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            roleid INTEGER NOT NULL,
            contextid INTEGER NOT NULL,
            userid INTEGER NOT NULL
        );

        CREATE TABLE mdl_enrol (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            enrol TEXT NOT NULL DEFAULT 'manual',
            courseid INTEGER NOT NULL,
            status INTEGER NOT NULL DEFAULT 0
        );

        CREATE TABLE mdl_user_enrolments (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            status INTEGER NOT NULL DEFAULT 0,
            enrolid INTEGER NOT NULL,
            userid INTEGER NOT NULL
        );

        CREATE TABLE mdl_groups (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            courseid INTEGER NOT NULL,
            name TEXT NOT NULL
        );

        CREATE TABLE mdl_groups_members (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            groupid INTEGER NOT NULL,
            userid INTEGER NOT NULL
        );

        CREATE TABLE mdl_modules (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL UNIQUE
        );

        CREATE TABLE mdl_course_modules (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            course INTEGER NOT NULL,
            module INTEGER NOT NULL,
            visible INTEGER NOT NULL DEFAULT 1,
            completion INTEGER NOT NULL DEFAULT 1,
            deletioninprogress INTEGER NOT NULL DEFAULT 0
        );

        CREATE TABLE mdl_course_modules_completion (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            coursemoduleid INTEGER NOT NULL,
            userid INTEGER NOT NULL,
            completionstate INTEGER NOT NULL DEFAULT 0,
            timemodified INTEGER NOT NULL DEFAULT 0
        );

        CREATE TABLE mdl_grade_items (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            courseid INTEGER NOT NULL,
            itemtype TEXT NOT NULL,
            itemmodule TEXT,
            itemname TEXT,
            grademax REAL NOT NULL DEFAULT 20.0
        );

        CREATE TABLE mdl_grade_grades (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            itemid INTEGER NOT NULL,
            userid INTEGER NOT NULL,
            finalgrade REAL,
            timemodified INTEGER NOT NULL DEFAULT 0
        );

        CREATE TABLE mdl_logstore_standard_log (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            eventname TEXT NOT NULL,
            userid INTEGER NOT NULL,
            courseid INTEGER NOT NULL DEFAULT 0,
            contextlevel INTEGER NOT NULL,
            contextinstanceid INTEGER NOT NULL DEFAULT 0,
            anonymous INTEGER NOT NULL DEFAULT 0,
            timecreated INTEGER NOT NULL
        );

        -- Custom local_ofpptdashboard tables (exact match to db/install.xml)
        CREATE TABLE mdl_local_ofppt_sessions (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            userid INTEGER NOT NULL,
            courseid INTEGER NOT NULL DEFAULT 0,
            session_start INTEGER NOT NULL,
            session_end INTEGER NOT NULL,
            duration_seconds INTEGER NOT NULL DEFAULT 0
        );

        CREATE TABLE mdl_local_ofppt_tickets (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            userid INTEGER NOT NULL,
            role_type TEXT NOT NULL DEFAULT 'stagiaire',
            efp_id INTEGER NOT NULL DEFAULT 0,
            courseid INTEGER NOT NULL DEFAULT 0,
            category TEXT NOT NULL DEFAULT 'technique',
            severity TEXT NOT NULL DEFAULT 'mineure',
            status TEXT NOT NULL DEFAULT 'ouvert',
            description TEXT,
            timecreated INTEGER NOT NULL DEFAULT 0,
            timeresolved INTEGER NOT NULL DEFAULT 0
        );

        CREATE TABLE mdl_local_ofppt_referentiels (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            secteur_id INTEGER NOT NULL DEFAULT 0,
            filiere_id INTEGER NOT NULL DEFAULT 0,
            doc_type TEXT NOT NULL DEFAULT 'programme_formation',
            title TEXT NOT NULL,
            version TEXT NOT NULL DEFAULT '1.0',
            timepublished INTEGER NOT NULL DEFAULT 0
        );

        CREATE TABLE mdl_local_ofppt_course_meta (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            courseid INTEGER NOT NULL UNIQUE,
            has_programme INTEGER NOT NULL DEFAULT 0,
            has_guide INTEGER NOT NULL DEFAULT 0,
            has_evaluations INTEGER NOT NULL DEFAULT 0,
            is_complete INTEGER NOT NULL DEFAULT 0,
            last_content_update INTEGER NOT NULL DEFAULT 0
        );

        CREATE TABLE mdl_local_ofppt_enote_grades (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            userid INTEGER NOT NULL,
            enote_matricule TEXT,
            courseid INTEGER NOT NULL,
            module_code TEXT,
            note_cc REAL,
            note_efm REAL,
            note_finale REAL NOT NULL DEFAULT 0.0,
            session_exam TEXT DEFAULT 'normale',
            timesynced INTEGER NOT NULL DEFAULT 0,
            UNIQUE(userid, courseid)
        );

        CREATE TABLE mdl_badge (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL,
            description TEXT NOT NULL,
            badge_type TEXT NOT NULL DEFAULT 'badge',
            icon TEXT NOT NULL DEFAULT 'fa-award'
        );

        CREATE TABLE mdl_badge_issued (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            badgeid INTEGER NOT NULL,
            userid INTEGER NOT NULL,
            courseid INTEGER NOT NULL DEFAULT 0,
            dateissued INTEGER NOT NULL
        );

        CREATE TABLE mdl_assign_submission (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            courseid INTEGER NOT NULL,
            userid INTEGER NOT NULL,
            status TEXT NOT NULL DEFAULT 'submitted',
            graded INTEGER NOT NULL DEFAULT 0,
            timemodified INTEGER NOT NULL
        );

        CREATE TABLE mdl_local_ofppt_auth_events (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            username TEXT NOT NULL,
            event_type TEXT NOT NULL,
            ip TEXT NOT NULL DEFAULT '127.0.0.1',
            timecreated INTEGER NOT NULL
        );

        CREATE INDEX idx_sess_user_start ON mdl_local_ofppt_sessions(userid, session_start);
        CREATE INDEX idx_sess_course_start ON mdl_local_ofppt_sessions(courseid, session_start);
        CREATE INDEX idx_log_user_course_time ON mdl_logstore_standard_log(userid, courseid, timecreated);
        CREATE INDEX idx_enote_course ON mdl_local_ofppt_enote_grades(courseid, userid);
        """
    )
    conn.commit()


def seed_data(conn: sqlite3.Connection) -> None:
    rng = random.Random(202604)
    cur = conn.cursor()
    now = int(time.time())
    day = 86400

    # 1. Roles
    roles = [
        ("Administrateur Central OFPPT", "mgmt3", 1),
        ("Directeur Régional (DR/SCQ)", "mgmt2", 2),
        ("Directeur Complexe / EFP", "mgmt1", 3),
        ("Formateur", "editingteacher", 4),
        ("Stagiaire", "student", 5),
    ]
    role_ids = {}
    for name, shortname, sortorder in roles:
        cur.execute(
            "INSERT INTO mdl_role (name, shortname, sortorder) VALUES (?, ?, ?)",
            (name, shortname, sortorder),
        )
        role_ids[shortname] = cur.lastrowid

    # System context
    cur.execute("INSERT INTO mdl_context (contextlevel, instanceid) VALUES (?, ?)", (CONTEXT_SYSTEM, 0))
    sys_ctx_id = cur.lastrowid

    # Site course (id=1)
    cur.execute(
        "INSERT INTO mdl_course (id, category, fullname, shortname, timemodified) VALUES (1, 0, 'OFPPT LMS', 'SITE', ?)",
        (now,),
    )

    # Modules types
    mod_names = ["url", "page", "h5pactivity", "resource", "assign", "quiz"]
    mod_ids = {}
    for m in mod_names:
        cur.execute("INSERT INTO mdl_modules (name) VALUES (?)", (m,))
        mod_ids[m] = cur.lastrowid

    # Helper to add category + context
    cat_ctx_ids = {}

    def add_category(name: str, parent: int, depth: int, parent_path: str) -> tuple[int, str]:
        cur.execute(
            "INSERT INTO mdl_course_categories (name, parent, sortorder, depth, path) VALUES (?, ?, 0, ?, '')",
            (name, parent, depth),
        )
        cid = cur.lastrowid
        path = f"{parent_path}/{cid}" if parent_path else f"/{cid}"
        cur.execute("UPDATE mdl_course_categories SET path = ?, sortorder = ? WHERE id = ?", (path, cid * 10, cid))
        cur.execute("INSERT INTO mdl_context (contextlevel, instanceid) VALUES (?, ?)", (CONTEXT_COURSECAT, cid))
        cat_ctx_ids[cid] = cur.lastrowid
        return cid, path

    # 2. OFPPT Hierarchy: All 12 Official DRs -> EFPs/CMC/ISTA -> Secteurs -> Filieres -> Modules
    # Each EFP has a performance tier ('high', 'medium', 'low') to test visual diagnostics!
    hierarchy_spec = [
        (
            "DR Casablanca-Settat",
            [
                ("ISTA NTIC Sidi Maarouf", "high", [
                    ("Digital & IA", [
                        ("Développement Digital (DEV)", ["M101 - Algorithmique & Python", "M102 - Développement Web Full-Stack"]),
                        ("Infrastructure Digitale (ID)", ["M103 - Administration Systèmes Linux", "M104 - Réseaux & Sécurité Cisco"]),
                    ]),
                ]),
                ("CMC Casablanca-Settat", "medium", [
                    ("Industrie & Automobile", [
                        ("Génie Mécanique & Productique", ["M201 - Conception CAO/DAO SolidWorks", "M202 - Maintenance Industrielle"]),
                    ]),
                    ("Gestion & Commerce", [
                        ("Gestion des Entreprises (GE)", ["M203 - Comptabilité Générale", "M204 - Marketing Digital"]),
                    ]),
                ]),
            ],
        ),
        (
            "DR Rabat-Salé-Kénitra",
            [
                ("ISTA Hay Nahda Rabat", "high", [
                    ("Digital & IA", [
                        ("Développement Digital (DEV)", ["M301 - Base de Données SQL & NoSQL", "M302 - Frameworks React & Laravel"]),
                    ]),
                ]),
                ("CMC Rabat-Salé-Kénitra", "medium", [
                    ("Tourisme & Hôtellerie", [
                        ("Management Hôtelier", ["M303 - Gestion Réception & Hébergement", "M304 - Qualité & Hygiène HACCP"]),
                    ]),
                ]),
            ],
        ),
        (
            "DR Tanger-Tétouan-Al Hoceïma",
            [
                ("ISTA NTIC Tanger", "high", [
                    ("Digital & IA", [
                        ("Infrastructure Digitale (ID)", ["M401 - Cloud Computing & Virtualisation", "M402 - Cybersécurité Opérationnelle"]),
                    ]),
                ]),
                ("ISTA Tétouan", "low", [
                    ("Gestion & Commerce", [
                        ("Commerce International", ["M403 - Logistique & Transit Douanier", "M404 - Négociation Commerciale"]),
                    ]),
                ]),
            ],
        ),
        (
            "DR Fès-Meknès",
            [
                ("ISTA Route Imouzzer Fès", "high", [
                    ("Digital & IA", [
                        ("Développement Digital (DEV)", ["M501 - Développement Mobile Flutter", "M502 - Architecture API REST"]),
                    ]),
                ]),
                ("CMC Fès-Meknès", "medium", [
                    ("Industrie & Automobile", [
                        ("Électromécanique des Systèmes Automatisés", ["M503 - Automatismes Industriels PLC", "M504 - Maintenance Préventive"]),
                    ]),
                ]),
            ],
        ),
        (
            "DR Oriental et Rif",
            [
                ("CMC Oriental (Nador)", "high", [
                    ("Industrie & Automobile", [
                        ("Génie Industriel & Logistique", ["M601 - Gestion de Production GPAO", "M602 - Supply Chain Management"]),
                    ]),
                ]),
                ("ISTA Oujda", "medium", [
                    ("Gestion & Commerce", [
                        ("Gestion des Entreprises (GE)", ["M603 - Contrôle de Gestion", "M604 - Fiscalité Marocaine"]),
                    ]),
                ]),
            ],
        ),
        (
            "DR Béni Mellal-Khénifra",
            [
                ("CMC Béni Mellal-Khénifra", "medium", [
                    ("Agro-industrie", [
                        ("Technicien Spécialisé Agroalimentaire", ["M701 - Contrôle Qualité Alimentaire", "M702 - Procédés de Transformation"]),
                    ]),
                ]),
                ("ISTA Khouribga", "low", [
                    ("Industrie & Automobile", [
                        ("Électricité de Maintenance Industrielle", ["M703 - Schémas Électriques", "M704 - Machines Tournantes"]),
                    ]),
                ]),
            ],
        ),
        (
            "DR Marrakech-Safi",
            [
                ("ISTA NTIC Syba Marrakech", "high", [
                    ("Digital & IA", [
                        ("Développement Digital (DEV)", ["M801 - Intelligence Artificielle Appliquée", "M802 - DevOps & Docker"]),
                    ]),
                ]),
                ("ISTA Hôtellerie Marrakech", "medium", [
                    ("Tourisme & Hôtellerie", [
                        ("Management Touristique", ["M803 - E-Tourisme & Réservation", "M804 - Gestion Événementielle"]),
                    ]),
                ]),
            ],
        ),
        (
            "DR Drâa-Tafilalet",
            [
                ("ISTA Errachidia", "medium", [
                    ("Énergies Renouvelables", [
                        ("Systèmes Photovoltaïques", ["M901 - Dimensionnement Solaire PV", "M902 - Maintenance Centrales Solaires"]),
                    ]),
                ]),
                ("ISTA Ouarzazate", "low", [
                    ("Tourisme & Hôtellerie", [
                        ("Accueil & Animation Touristique", ["M903 - Patrimoine & Guidage", "M904 - Communication Multilingue"]),
                    ]),
                ]),
            ],
        ),
        (
            "DR Souss-Massa",
            [
                ("CMC Souss-Massa (Agadir)", "high", [
                    ("Digital & IA", [
                        ("Infrastructure Digitale (ID)", ["M1001 - Administration Windows Server", "M1002 - Supervision Réseaux"]),
                    ]),
                ]),
                ("ISTA Inezgane", "medium", [
                    ("Agro-industrie", [
                        ("Logistique Export Agricole", ["M1003 - Chaîne du Froid", "M1004 - Normes Export UE"]),
                    ]),
                ]),
            ],
        ),
        (
            "DR Guelmim-Oued Noun",
            [
                ("ISTA Guelmim", "medium", [
                    ("BTP & Génie Civil", [
                        ("Gros Œuvres & Métré", ["M1101 - Lecture de Plans BTP", "M1102 - Topographie & Implantation"]),
                    ]),
                ]),
            ],
        ),
        (
            "DR Laâyoune-Sakia El Hamra",
            [
                ("CMC Laâyoune-Sakia El Hamra", "high", [
                    ("Énergies Renouvelables", [
                        ("Maintenance Éolienne & Solaire", ["M1201 - Systèmes Éoliens", "M1202 - Sécurité Haute Tension"]),
                    ]),
                ]),
            ],
        ),
        (
            "DR Dakhla-Oued Ed-Dahab",
            [
                ("ISTA Dakhla", "medium", [
                    ("Pêche & Logistique Portuaire", [
                        ("Exploitation Portuaire & Maritime", ["M1301 - Manutention Portuaire", "M1302 - Réglementation Maritime"]),
                    ]),
                ]),
            ],
        ),
    ]

    dr_ids = []
    efp_meta = {}  # efpid -> {name, drid, tier, courses}
    all_courses = []  # list of dicts

    for dr_name, efps in hierarchy_spec:
        dr_id, dr_path = add_category(dr_name, 0, 1, "")
        dr_ids.append((dr_id, dr_name))

        for efp_name, tier, secteurs in efps:
            efp_id, efp_path = add_category(efp_name, dr_id, 2, dr_path)
            efp_meta[efp_id] = {"name": efp_name, "drid": dr_id, "tier": tier, "courses": []}

            for sec_name, filieres in secteurs:
                sec_id, sec_path = add_category(sec_name, efp_id, 3, efp_path)

                for fil_name, modules in filieres:
                    fil_id, fil_path = add_category(fil_name, sec_id, 4, sec_path)

                    # Add referentiels for this filiere
                    for dtype, label, ver in [
                        ("programme_formation", f"Programme de Formation — {fil_name}", "2026.1"),
                        ("guide_structurant", f"Guide Structurant — {fil_name}", "2026.1"),
                    ]:
                        cur.execute(
                            """INSERT INTO mdl_local_ofppt_referentiels
                               (secteur_id, filiere_id, doc_type, title, version, timepublished)
                               VALUES (?, ?, ?, ?, ?, ?)""",
                            (sec_id, fil_id, dtype, label, ver, now - rng.randint(5, 80) * day),
                        )
                    if rng.random() > 0.35:
                        cur.execute(
                            """INSERT INTO mdl_local_ofppt_referentiels
                               (secteur_id, filiere_id, doc_type, title, version, timepublished)
                               VALUES (?, ?, 'referentiel', ?, '2.0', ?)""",
                            (sec_id, fil_id, f"Référentiel Métier & Compétences — {fil_name}", now - rng.randint(10, 60) * day),
                        )

                    for m_fullname in modules:
                        m_short = m_fullname.split(" - ")[0].strip()
                        updated_recently = (tier == "high") or (tier == "medium" and rng.random() > 0.35)
                        tmod = now - rng.randint(3, 45) * day if updated_recently else now - rng.randint(120, 260) * day
                        cur.execute(
                            "INSERT INTO mdl_course (category, fullname, shortname, timemodified) VALUES (?, ?, ?, ?)",
                            (fil_id, m_fullname, m_short, tmod),
                        )
                        cid = cur.lastrowid
                        cur.execute("INSERT INTO mdl_context (contextlevel, instanceid) VALUES (?, ?)", (CONTEXT_COURSE, cid))
                        c_ctx = cur.lastrowid
                        cur.execute("INSERT INTO mdl_enrol (enrol, courseid, status) VALUES ('manual', ?, 0)", (cid,))
                        enrol_id = cur.lastrowid

                        # Course completeness metadata
                        has_prog = 1 if tier != "low" or rng.random() > 0.4 else 0
                        has_guide = 1 if tier == "high" or rng.random() > 0.45 else 0
                        has_eval = 1
                        is_comp = 1 if (has_prog and has_guide and has_eval) else 0
                        cur.execute(
                            """INSERT INTO mdl_local_ofppt_course_meta
                               (courseid, has_programme, has_guide, has_evaluations, is_complete, last_content_update)
                               VALUES (?, ?, ?, ?, ?, ?)""",
                            (cid, has_prog, has_guide, has_eval, is_comp, tmod),
                        )

                        # Create 6 course modules (activities: video/url, page, pdf/resource, assign, quiz1, quiz2)
                        cmods = []
                        for modtype in ["url", "page", "resource", "resource", "assign", "quiz"]:
                            cur.execute(
                                "INSERT INTO mdl_course_modules (course, module, visible, completion, deletioninprogress) VALUES (?, ?, 1, 1, 0)",
                                (cid, mod_ids[modtype]),
                            )
                            cmods.append((cur.lastrowid, modtype))

                        # Grade items: course total + quiz + assign
                        cur.execute(
                            "INSERT INTO mdl_grade_items (courseid, itemtype, itemmodule, itemname, grademax) VALUES (?, 'course', NULL, 'Total du module', 20.0)",
                            (cid,),
                        )
                        gi_course = cur.lastrowid
                        cur.execute(
                            "INSERT INTO mdl_grade_items (courseid, itemtype, itemmodule, itemname, grademax) VALUES (?, 'mod', 'quiz', 'Évaluation Quiz', 20.0)",
                            (cid,),
                        )
                        gi_quiz = cur.lastrowid
                        cur.execute(
                            "INSERT INTO mdl_grade_items (courseid, itemtype, itemmodule, itemname, grademax) VALUES (?, 'mod', 'assign', 'TP / Examen Pratique', 20.0)",
                            (cid,),
                        )
                        gi_assign = cur.lastrowid

                        cinfo = {
                            "id": cid,
                            "ctx": c_ctx,
                            "enrol": enrol_id,
                            "efpid": efp_id,
                            "drid": dr_id,
                            "secid": sec_id,
                            "filid": fil_id,
                            "tier": tier,
                            "short": m_short,
                            "cmods": cmods,
                            "gi_course": gi_course,
                            "gi_quiz": gi_quiz,
                            "gi_assign": gi_assign,
                        }
                        all_courses.append(cinfo)
                        efp_meta[efp_id]["courses"].append(cinfo)

    # 3. Users: Central Admin, DR Directors, EFP Directors, Trainers, Trainees
    default_pw_hash = hash_password(DEFAULT_DEMO_PASSWORD)

    def add_user(username: str, first: str, last: str) -> int:
        email = f"{username}@ofppt-edu.ma"
        cur.execute(
            "INSERT INTO mdl_user (username, password, firstname, lastname, email) VALUES (?, ?, ?, ?, ?)",
            (username, default_pw_hash, first, last, email),
        )
        return cur.lastrowid

    # Mgmt 3 - Central Admin
    admin_uid = add_user("admin.central", "Mohamed", "El Mansouri (Admin Central)")
    cur.execute(
        "INSERT INTO mdl_role_assignments (roleid, contextid, userid) VALUES (?, ?, ?)",
        (role_ids["mgmt3"], sys_ctx_id, admin_uid),
    )

    # Mgmt 2 - Regional Directors (1 per DR for all 12 DRs)
    dr_directors = [
        ("dr.casablanca", "Nadia", "Alaoui"),
        ("dr.rabat", "Hassan", "Benjelloun"),
        ("dr.tanger", "Samira", "Chraibi"),
        ("dr.fes", "Abdelilah", "Berrada"),
        ("dr.oriental", "Mounir", "El Yousfi"),
        ("dr.benimellal", "Siham", "Tounsi"),
        ("dr.marrakech", "Khalid", "Benslimane"),
        ("dr.draa", "Naima", "Ouhammou"),
        ("dr.souss", "Driss", "Ait Brahim"),
        ("dr.guelmim", "Fatima Zahra", "Amghar"),
        ("dr.laayoune", "Brahim", "El Khattat"),
        ("dr.dakhla", "Amina", "Boussaid"),
    ]
    for (dr_id, _), (uname, fn, ln) in zip(dr_ids, dr_directors):
        uid = add_user(uname, fn, ln)
        cur.execute(
            "INSERT INTO mdl_role_assignments (roleid, contextid, userid) VALUES (?, ?, ?)",
            (role_ids["mgmt2"], cat_ctx_ids[dr_id], uid),
        )

    # Mgmt 1 - EFP Directors (1 per EFP)
    efp_dir_pool = [
        ("dir.sidimaarouf", "Rachid", "Tazi"),
        ("dir.cmccasa", "Latifa", "Berrada"),
        ("dir.haynahda", "Omar", "Fassi"),
        ("dir.cmcrabat", "Khadija", "Idrissi"),
        ("dir.ntictanger", "Mustapha", "Bennani"),
        ("dir.tetouan", "Zineb", "Lahlou"),
    ]
    for idx_e, efp_id in enumerate(efp_meta.keys()):
        if idx_e < len(efp_dir_pool):
            uname, fn, ln = efp_dir_pool[idx_e]
        else:
            uname = f"dir.efp{efp_id}"
            fn = f"Directeur{idx_e + 1}"
            ln = efp_meta[efp_id]["name"].split()[0]
        uid = add_user(uname, fn, ln)
        cur.execute(
            "INSERT INTO mdl_role_assignments (roleid, contextid, userid) VALUES (?, ?, ?)",
            (role_ids["mgmt1"], cat_ctx_ids[efp_id], uid),
        )

    # Formateurs (2 per EFP)
    trainer_firsts = [
        "Karim", "Salma", "Amine", "Hajar", "Yassine", "Imane",
        "Tarik", "Meryem", "Hamza", "Loubna", "Mehdi", "Sanaa",
        "Adil", "Nawal", "Hicham", "Kawtar", "Saad", "Soukaina",
    ]
    trainer_lasts = [
        "Bennani", "Ouali", "Chakiri", "Moutawakil", "Kettani", "Rami",
        "Sabiri", "Ziani", "Fikri", "Senhaji", "Haddad", "El Fassi",
        "Berrada", "Tazi", "Alami", "Idrissi", "Filali", "Skalli",
    ]
    trainer_ids_by_efp = {}
    t_idx = 0
    for efp_id, meta in efp_meta.items():
        trainer_ids_by_efp[efp_id] = []
        for _ in range(2):
            fn = trainer_firsts[t_idx % len(trainer_firsts)]
            ln = trainer_lasts[t_idx % len(trainer_lasts)]
            uname = f"form.{fn.lower()}.{ln.lower().replace(' ', '')}" if t_idx < 12 else f"form.{t_idx + 1:02d}.{ln.lower().replace(' ', '')}"
            t_uid = add_user(uname, fn, ln)
            trainer_ids_by_efp[efp_id].append(t_uid)
            t_idx += 1

        # Assign trainers to EFP courses
        for idx_c, cinfo in enumerate(meta["courses"]):
            assigned_trainer = trainer_ids_by_efp[efp_id][idx_c % 2]
            cur.execute(
                "INSERT INTO mdl_role_assignments (roleid, contextid, userid) VALUES (?, ?, ?)",
                (role_ids["editingteacher"], cinfo["ctx"], assigned_trainer),
            )
            cur.execute(
                "INSERT INTO mdl_user_enrolments (status, enrolid, userid) VALUES (0, ?, ?)",
                (cinfo["enrol"], assigned_trainer),
            )
            # Trainer sessions
            num_tsess = rng.randint(8, 20) if meta["tier"] != "low" else rng.randint(2, 7)
            for _ in range(num_tsess):
                s_start = now - rng.randint(1, 80) * day + rng.randint(28800, 64800)
                dur = rng.randint(900, 4200)
                cur.execute(
                    """INSERT INTO mdl_local_ofppt_sessions (userid, courseid, session_start, session_end, duration_seconds)
                       VALUES (?, ?, ?, ?, ?)""",
                    (assigned_trainer, cinfo["id"], s_start, s_start + dur, dur),
                )

    # Stagiaires (10 per EFP = 60)
    first_names = [
        "Youssef", "Aya", "Anas", "Fatima", "Othmane", "Chaimae", "Ayoub", "Sara",
        "Soufiane", "Kenza", "Bilal", "Nour", "Zakaria", "Hiba", "Ilias", "Ines",
        "Reda", "Marwa", "Walid", "Ghita",
    ]
    last_names = [
        "El Amrani", "Bensaid", "Bouzidi", "Chaoui", "El Haddad", "Jebli",
        "Khalfi", "Lmrabet", "Mansouri", "Naciri", "Ouazzani", "Rahmouni",
        "Saadi", "Tahiri", "Zouhair",
    ]

    student_counter = 0
    for efp_id, meta in efp_meta.items():
        tier = meta["tier"]
        efp_students = []

        # Group courses by Filiere so each trainee belongs to ONE single Filiere and ONE group!
        courses_by_fil: dict[int, list[dict]] = {}
        for cinfo in meta["courses"]:
            courses_by_fil.setdefault(cinfo["filid"], []).append(cinfo)

        for fil_idx, (fil_id, fil_courses) in enumerate(courses_by_fil.items()):
            fil_students = []
            for s_i in range(8):
                student_counter += 1
                fn = first_names[(student_counter - 1) % len(first_names)]
                ln = last_names[(student_counter * 3) % len(last_names)]
                uname = f"stag.{student_counter:03d}"
                suid = add_user(uname, fn, ln)
                cur.execute(
                    "INSERT INTO mdl_role_assignments (roleid, contextid, userid) VALUES (?, ?, ?)",
                    (role_ids["student"], sys_ctx_id, suid),
                )
                fil_students.append((suid, s_i))
                efp_students.append((suid, s_i))

            # Create 2 groups per module (consistent group code per filiere)
            for cinfo in fil_courses:
                cid = cinfo["id"]
                grp_prefix = f"F{fil_id}-G"
                cur.execute("INSERT INTO mdl_groups (courseid, name) VALUES (?, ?)", (cid, f"{grp_prefix}1 ({cinfo['short']})"))
                g1 = cur.lastrowid
                cur.execute("INSERT INTO mdl_groups (courseid, name) VALUES (?, ?)", (cid, f"{grp_prefix}2 ({cinfo['short']})"))
                g2 = cur.lastrowid

                for suid, s_i in fil_students:
                    cur.execute(
                        "INSERT INTO mdl_role_assignments (roleid, contextid, userid) VALUES (?, ?, ?)",
                        (role_ids["student"], cinfo["ctx"], suid),
                    )
                    cur.execute(
                        "INSERT INTO mdl_user_enrolments (status, enrolid, userid) VALUES (0, ?, ?)",
                        (cinfo["enrol"], suid),
                    )
                    cur.execute(
                        "INSERT INTO mdl_groups_members (groupid, userid) VALUES (?, ?)",
                        (g1 if s_i < 4 else g2, suid),
                    )

                    # Tier-driven performance realism
                    if tier == "high":
                        active_prob = 0.92
                        comp_prob = rng.uniform(0.75, 1.0)
                        base_grade = rng.uniform(12.5, 19.0)
                        sess_range = (10, 22)
                    elif tier == "medium":
                        active_prob = 0.72
                        comp_prob = rng.uniform(0.45, 0.85)
                        base_grade = rng.uniform(9.5, 15.5)
                        sess_range = (5, 13)
                    else:
                        active_prob = 0.42
                        comp_prob = rng.uniform(0.10, 0.50)
                        base_grade = rng.uniform(5.0, 11.5)
                        sess_range = (1, 5)

                    is_active = rng.random() < active_prob

                    # Module completions + view logs
                    for cmid, modtype in cinfo["cmods"]:
                        completed = 1 if (is_active and rng.random() < comp_prob) else 0
                        t_event = now - rng.randint(1, 75) * day
                        cur.execute(
                            """INSERT INTO mdl_course_modules_completion (coursemoduleid, userid, completionstate, timemodified)
                               VALUES (?, ?, ?, ?)""",
                            (cmid, suid, completed, t_event),
                        )
                        if is_active and (completed or rng.random() < 0.45):
                            cur.execute(
                                """INSERT INTO mdl_logstore_standard_log
                                   (eventname, userid, courseid, contextlevel, contextinstanceid, anonymous, timecreated)
                                   VALUES ('\\core\\event\\course_module_viewed', ?, ?, ?, ?, 0, ?)""",
                                (suid, cid, CONTEXT_MODULE, cmid, t_event),
                            )

                    # Official Grades synced from OFPPT eNote platform (40% CC + 60% EFM) + Moodle gradebook
                    if is_active:
                        note_cc = round(min(20.0, max(2.0, base_grade + rng.uniform(-1.5, 1.5))), 2)
                        note_efm = round(min(20.0, max(2.0, base_grade + rng.uniform(-1.5, 1.5))), 2)
                        note_finale = round((0.40 * note_cc) + (0.60 * note_efm), 2)
                        t_grade = now - rng.randint(2, 60) * day
                        matricule = f"CEF2026{suid:05d}"
                        session_exam = "rattrapage" if note_finale < 10.0 and rng.random() > 0.5 else "normale"
                        cur.execute(
                            """INSERT INTO mdl_local_ofppt_enote_grades
                               (userid, enote_matricule, courseid, module_code, note_cc, note_efm, note_finale, session_exam, timesynced)
                               VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)""",
                            (suid, matricule, cid, cinfo["short"], note_cc, note_efm, note_finale, session_exam, t_grade),
                        )
                        cur.execute(
                            "INSERT INTO mdl_grade_grades (itemid, userid, finalgrade, timemodified) VALUES (?, ?, ?, ?)",
                            (cinfo["gi_quiz"], suid, note_cc, t_grade),
                        )
                        cur.execute(
                            "INSERT INTO mdl_grade_grades (itemid, userid, finalgrade, timemodified) VALUES (?, ?, ?, ?)",
                            (cinfo["gi_assign"], suid, note_efm, t_grade),
                        )
                        cur.execute(
                            "INSERT INTO mdl_grade_grades (itemid, userid, finalgrade, timemodified) VALUES (?, ?, ?, ?)",
                            (cinfo["gi_course"], suid, note_finale, t_grade),
                        )

                        # Sessions (from simulated activity)
                        for _ in range(rng.randint(*sess_range)):
                            s_start = now - rng.randint(1, 85) * day + rng.randint(28800, 75600)
                            dur = rng.randint(600, 4800)
                            cur.execute(
                                """INSERT INTO mdl_local_ofppt_sessions (userid, courseid, session_start, session_end, duration_seconds)
                                   VALUES (?, ?, ?, ?, ?)""",
                                (suid, cid, s_start, s_start + dur, dur),
                            )

                        # Assignment submissions (for Formateur pending-grading KPI)
                        is_graded = 1 if rng.random() > 0.28 else 0
                        cur.execute(
                            """INSERT INTO mdl_assign_submission (courseid, userid, status, graded, timemodified)
                               VALUES (?, ?, 'submitted', ?, ?)""",
                            (cid, suid, is_graded, now - rng.randint(1, 20) * day),
                        )

        # Tickets / Anomalies for this EFP
        ticket_descs = [
            ("technique", "mineure", "Vidéo lente à charger sur le module"),
            ("technique", "majeure", "Erreur d'accès au quiz d'évaluation"),
            ("technique", "critique", "Indisponibilité temporaire du serveur de TP"),
            ("pedagogique", "mineure", "Support PDF manquant sur la séance 4"),
            ("pedagogique", "majeure", "Décalage entre le guide structurant et le TP"),
            ("autre", "mineure", "Demande de réaffectation de groupe"),
        ]
        num_tickets = 4 if tier == "high" else (7 if tier == "medium" else 11)
        for _ in range(num_tickets):
            cat, sev, desc = rng.choice(ticket_descs)
            role_type = rng.choice(["stagiaire", "stagiaire", "formateur"])
            author = rng.choice([s[0] for s in efp_students]) if role_type == "stagiaire" else rng.choice(trainer_ids_by_efp[efp_id])
            cinfo = rng.choice(meta["courses"])
            status = rng.choice(["ouvert", "en_cours", "resolu", "resolu"])
            t_cr = now - rng.randint(2, 70) * day
            t_res = t_cr + rng.randint(1, 5) * day if status == "resolu" else 0
            cur.execute(
                """INSERT INTO mdl_local_ofppt_tickets
                   (userid, role_type, efp_id, courseid, category, severity, status, description, timecreated, timeresolved)
                   VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)""",
                (author, role_type, efp_id, cinfo["id"], cat, sev, status, desc, t_cr, t_res),
            )

    # Badges, Certificates & Auth Security Events
    badge_defs = [
        ("Excellence Académique OFPPT", "Moyenne supérieure à 14/20 sur eNote", "distinction", "fa-trophy"),
        ("Certificat de Compétence Numérique", "Module achevé à 100% avec validation EFM", "certificat", "fa-certificate"),
        ("Assiduité Exemplaire", "Présence régulière sur la plateforme OLMS", "badge", "fa-medal"),
        ("Top Projet Pratique", "Note EFM >= 15/20 sur les travaux pratiques", "badge", "fa-star"),
    ]
    badge_ids = []
    for bn, bd, bt, bi in badge_defs:
        cur.execute("INSERT INTO mdl_badge (name, description, badge_type, icon) VALUES (?, ?, ?, ?)", (bn, bd, bt, bi))
        badge_ids.append(cur.lastrowid)

    # Issue badges to active trainees (guarantee stag.001 has 3 badges/certificates)
    stag_rows = cur.execute("SELECT id, username FROM mdl_user WHERE username LIKE 'stag.%'").fetchall()
    for suid, uname in stag_rows:
        cnt_b = 3 if uname == "stag.001" else rng.randint(0, 3)
        for bid in rng.sample(badge_ids, k=cnt_b):
            cur.execute(
                "INSERT INTO mdl_badge_issued (badgeid, userid, courseid, dateissued) VALUES (?, ?, 0, ?)",
                (bid, suid, now - rng.randint(2, 50) * day),
            )

    # Seed realistic auth & security events (including failed login probes for intrusion detection)
    for uname, ev, ip, delta in [
        ("admin.central", "login_success", "10.20.1.14", 3600),
        ("dr.casablanca", "login_success", "10.20.4.22", 7200),
        ("unknown_probe", "login_failed", "185.220.101.45", 5400),
        ("root", "login_failed", "185.220.101.45", 5380),
        ("admin", "login_failed", "194.26.135.88", 14200),
        ("stag.001", "login_success", "41.140.12.9", 1800),
    ]:
        cur.execute(
            "INSERT INTO mdl_local_ofppt_auth_events (username, event_type, ip, timecreated) VALUES (?, ?, ?, ?)",
            (uname, ev, ip, now - delta),
        )

    conn.commit()


def main() -> None:
    if os.path.exists(DB_PATH):
        os.remove(DB_PATH)
    conn = sqlite3.connect(DB_PATH)
    create_schema(conn)
    seed_data(conn)

    cur = conn.cursor()
    summary = {}
    for tbl in [
        "mdl_course_categories", "mdl_course", "mdl_user", "mdl_groups",
        "mdl_local_ofppt_enote_grades", "mdl_local_ofppt_sessions", "mdl_local_ofppt_tickets",
        "mdl_local_ofppt_referentiels", "mdl_local_ofppt_course_meta",
    ]:
        summary[tbl] = cur.execute(f"SELECT COUNT(*) FROM {tbl}").fetchone()[0]
    conn.close()

    print(f"Created Moodle OFPPT sandbox DB: {DB_PATH}")
    for k, v in summary.items():
        print(f"  - {k}: {v} rows")


if __name__ == "__main__":
    main()
