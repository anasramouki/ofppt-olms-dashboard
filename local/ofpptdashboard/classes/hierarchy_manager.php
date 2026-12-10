<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * OFPPT Hierarchy Manager: resolves organizational tree & enforces strict server-side scope.
 *
 * Expected Moodle course_categories hierarchy:
 * - Depth 1: Direction Regionale (DR)
 * - Depth 2: Complexe / CMC / EFP
 * - Depth 3: Secteur
 * - Depth 4: Filiere
 * - Course : Module
 * - Group  : Groupe pedagogique
 *
 * @package    local_ofpptdashboard
 * @copyright  2026 OFPPT
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_ofpptdashboard;

defined('MOODLE_INTERNAL') || die();

/**
 * Class hierarchy_manager
 */
class hierarchy_manager {

    /** Profile constants. */
    public const PROFILE_STAGIAIRE = 'stagiaire';
    public const PROFILE_FORMATEUR = 'formateur';
    public const PROFILE_MGMT1     = 'mgmt1';
    public const PROFILE_MGMT2     = 'mgmt2';
    public const PROFILE_MGMT3     = 'mgmt3';

    /** Category depth mapping. */
    public const DEPTH_DR      = 1;
    public const DEPTH_EFP     = 2;
    public const DEPTH_SECTEUR = 3;
    public const DEPTH_FILIERE = 4;

    /**
     * Returns all profiles the user is authorized to view, ordered from highest to lowest privilege.
     *
     * @param int $userid
     * @return string[]
     */
    public static function get_available_profiles(int $userid): array {
        $profiles = [];
        $sysctx = \context_system::instance();

        if (is_siteadmin($userid) || has_capability('local/ofpptdashboard:viewmgmt3', $sysctx, $userid)) {
            $profiles[] = self::PROFILE_MGMT3;
        }
        if (self::user_has_category_capability($userid, 'local/ofpptdashboard:viewmgmt2', self::DEPTH_DR)
            || has_capability('local/ofpptdashboard:viewmgmt2', $sysctx, $userid)) {
            $profiles[] = self::PROFILE_MGMT2;
        }
        if (self::user_has_category_capability($userid, 'local/ofpptdashboard:viewmgmt1', self::DEPTH_EFP)
            || has_capability('local/ofpptdashboard:viewmgmt1', $sysctx, $userid)) {
            $profiles[] = self::PROFILE_MGMT1;
        }
        if (!empty(self::get_trainer_courseids($userid))
            || has_capability('local/ofpptdashboard:viewformateur', $sysctx, $userid)) {
            $profiles[] = self::PROFILE_FORMATEUR;
        }
        if (has_capability('local/ofpptdashboard:viewstagiaire', $sysctx, $userid)) {
            $profiles[] = self::PROFILE_STAGIAIRE;
        }

        return array_values(array_unique($profiles));
    }

    /**
     * Resolves and strictly validates the active profile for the current user.
     *
     * @param int $userid
     * @param string $requested
     * @return string
     * @throws \required_capability_exception
     */
    public static function require_valid_profile(int $userid, string $requested = ''): string {
        $available = self::get_available_profiles($userid);
        if (empty($available)) {
            throw new \required_capability_exception(
                \context_system::instance(),
                'local/ofpptdashboard:viewstagiaire',
                'noaccess',
                'local_ofpptdashboard'
            );
        }

        if ($requested !== '') {
            if (!in_array($requested, $available, true)) {
                throw new \required_capability_exception(
                    \context_system::instance(),
                    'local/ofpptdashboard:view' . $requested,
                    'invalidprofile',
                    'local_ofpptdashboard'
                );
            }
            return $requested;
        }

        return $available[0];
    }

    /**
     * Checks if user has a capability on at least one course category at the given depth.
     *
     * @param int $userid
     * @param string $capability
     * @param int $depth
     * @return bool
     */
    public static function user_has_category_capability(int $userid, string $capability, int $depth): bool {
        return !empty(self::get_user_scoped_categoryids($userid, $capability, $depth));
    }

    /**
     * Returns category IDs at a specific depth where the user holds the given capability.
     *
     * @param int $userid
     * @param string $capability
     * @param int $depth
     * @return int[]
     */
    public static function get_user_scoped_categoryids(int $userid, string $capability, int $depth): array {
        global $DB;

        $cats = $DB->get_records('course_categories', ['depth' => $depth], 'sortorder ASC', 'id');
        if (empty($cats)) {
            return [];
        }

        $allowed = [];
        foreach ($cats as $cat) {
            $ctx = \context_coursecat::instance($cat->id, IGNORE_MISSING);
            if ($ctx && has_capability($capability, $ctx, $userid)) {
                $allowed[] = (int)$cat->id;
            }
        }
        return $allowed;
    }

    /**
     * Returns course IDs where the user is assigned as a trainer (teacher / editingteacher).
     *
     * @param int $userid
     * @return int[]
     */
    public static function get_trainer_courseids(int $userid): array {
        global $DB;

        $sql = "SELECT DISTINCT ctx.instanceid AS courseid
                  FROM {role_assignments} ra
                  JOIN {role} r ON r.id = ra.roleid
                  JOIN {context} ctx ON ctx.id = ra.contextid AND ctx.contextlevel = :ctxlevel
                  JOIN {course} c ON c.id = ctx.instanceid AND c.id <> :siteid
                 WHERE ra.userid = :userid
                   AND r.shortname IN ('editingteacher', 'teacher')";
        $params = [
            'ctxlevel' => CONTEXT_COURSE,
            'siteid'   => SITEID,
            'userid'   => $userid,
        ];
        $records = $DB->get_records_sql($sql, $params);
        return array_map('intval', array_keys($records));
    }

    /**
     * Returns course IDs where the user is enrolled as a student (stagiaire).
     *
     * @param int $userid
     * @return int[]
     */
    public static function get_student_courseids(int $userid): array {
        global $DB;

        $sql = "SELECT DISTINCT e.courseid
                  FROM {user_enrolments} ue
                  JOIN {enrol} e ON e.id = ue.enrolid
                  JOIN {course} c ON c.id = e.courseid AND c.id <> :siteid
                 WHERE ue.userid = :userid
                   AND ue.status = 0
                   AND e.status = 0";
        $records = $DB->get_records_sql($sql, ['userid' => $userid, 'siteid' => SITEID]);
        return array_map('intval', array_keys($records));
    }

    /**
     * Enforces strict server-side data isolation and locks unauthorized filters based on profile.
     *
     * @param int $userid
     * @param string $profile
     * @param array $rawfilters
     * @return array{filters: array, locked: array, allowed_drids: int[], allowed_efpids: int[], allowed_courseids: int[], allowed_userids: int[]}
     */
    public static function enforce_scope(int $userid, string $profile, array $rawfilters): array {
        $filters = [
            'drid'       => (int)($rawfilters['drid'] ?? 0),
            'efpid'      => (int)($rawfilters['efpid'] ?? 0),
            'secteurid'  => (int)($rawfilters['secteurid'] ?? 0),
            'filiereid'  => (int)($rawfilters['filiereid'] ?? 0),
            'courseid'   => (int)($rawfilters['courseid'] ?? 0),
            'groupid'    => (int)($rawfilters['groupid'] ?? 0),
            'trainerid'  => (int)($rawfilters['trainerid'] ?? 0),
            'studentid'  => (int)($rawfilters['studentid'] ?? 0),
            'datefrom'   => (int)($rawfilters['datefrom'] ?? (time() - 90 * DAYSECS)),
            'dateto'     => (int)($rawfilters['dateto'] ?? time()),
            'status'     => self::sanitize_status((string)($rawfilters['status'] ?? '')),
            'compareby'  => in_array((string)($rawfilters['compareby'] ?? ''), ['dr', 'efp', 'secteur', 'filiere'], true)
                ? (string)$rawfilters['compareby'] : '',
            'search'     => trim((string)($rawfilters['search'] ?? '')),
            'sortby'     => trim((string)($rawfilters['sortby'] ?? '')),
            'sortdir'    => strtoupper((string)($rawfilters['sortdir'] ?? 'DESC')) === 'ASC' ? 'ASC' : 'DESC',
            'page'       => max(0, (int)($rawfilters['page'] ?? 0)),
            'perpage'    => min(100, max(5, (int)($rawfilters['perpage'] ?? 20))),
        ];

        if ($filters['datefrom'] <= 0) {
            $filters['datefrom'] = time() - 90 * DAYSECS;
        }
        if ($filters['dateto'] <= 0 || $filters['dateto'] < $filters['datefrom']) {
            $filters['dateto'] = time();
        }

        $locked = [
            'drid'      => false,
            'efpid'     => false,
            'secteurid' => false,
            'filiereid' => false,
            'courseid'  => false,
            'groupid'   => false,
            'trainerid' => false,
            'studentid' => false,
        ];

        $alloweddrids     = [];
        $allowedefpids    = [];
        $allowedcourseids = [];
        $alloweduserids   = [];

        switch ($profile) {
            case self::PROFILE_STAGIAIRE:
                $locked['drid']      = true;
                $locked['efpid']     = true;
                $locked['secteurid'] = true;
                $locked['filiereid'] = true;
                $locked['groupid']   = true;
                $locked['studentid'] = true;

                $filters['studentid'] = $userid;
                $alloweduserids       = [$userid];
                $allowedcourseids     = self::get_student_courseids($userid);

                $ancestors = self::resolve_ancestors_for_courses($allowedcourseids);
                $alloweddrids  = $ancestors['drids'];
                $allowedefpids = $ancestors['efpids'];
                $filters['drid']      = $alloweddrids[0] ?? 0;
                $filters['efpid']     = $allowedefpids[0] ?? 0;
                $filters['secteurid'] = $ancestors['secteurids'][0] ?? 0;
                $filters['filiereid'] = $ancestors['filiereids'][0] ?? 0;

                // Lock student to their own pedagogical group.
                $mygroups = self::get_user_groupids($userid, $allowedcourseids);
                if (!empty($mygroups)) {
                    $filters['groupid'] = $mygroups[0];
                }

                if ($filters['courseid'] > 0 && !in_array($filters['courseid'], $allowedcourseids, true)) {
                    $filters['courseid'] = 0;
                }
                break;

            case self::PROFILE_FORMATEUR:
                $locked['drid']      = true;
                $locked['efpid']     = true;
                $locked['trainerid'] = true;

                $filters['trainerid'] = $userid;
                $allowedcourseids     = self::get_trainer_courseids($userid);

                $ancestors = self::resolve_ancestors_for_courses($allowedcourseids);
                $alloweddrids  = $ancestors['drids'];
                $allowedefpids = $ancestors['efpids'];
                $filters['drid']  = $alloweddrids[0] ?? 0;
                $filters['efpid'] = $allowedefpids[0] ?? 0;

                if ($filters['courseid'] > 0 && !in_array($filters['courseid'], $allowedcourseids, true)) {
                    $filters['courseid'] = 0;
                }
                break;

            case self::PROFILE_MGMT1:
                $locked['drid']  = true;
                $locked['efpid'] = true;

                $allowedefpids = self::get_user_scoped_categoryids($userid, 'local/ofpptdashboard:viewmgmt1', self::DEPTH_EFP);
                if (empty($allowedefpids) && is_siteadmin($userid)) {
                    $allowedefpids = self::get_all_categoryids_by_depth(self::DEPTH_EFP);
                }

                if ($filters['efpid'] <= 0 || !in_array($filters['efpid'], $allowedefpids, true)) {
                    $filters['efpid'] = $allowedefpids[0] ?? 0;
                }
                $parentdr = self::get_parent_categoryid($filters['efpid']);
                $alloweddrids = $parentdr > 0 ? [$parentdr] : [];
                $filters['drid'] = $parentdr;

                $allowedcourseids = self::get_courseids_under_categories($filters['efpid'] > 0 ? [$filters['efpid']] : $allowedefpids);
                break;

            case self::PROFILE_MGMT2:
                $locked['drid'] = true;

                $alloweddrids = self::get_user_scoped_categoryids($userid, 'local/ofpptdashboard:viewmgmt2', self::DEPTH_DR);
                if (empty($alloweddrids) && is_siteadmin($userid)) {
                    $alloweddrids = self::get_all_categoryids_by_depth(self::DEPTH_DR);
                }

                if ($filters['drid'] <= 0 || !in_array($filters['drid'], $alloweddrids, true)) {
                    $filters['drid'] = $alloweddrids[0] ?? 0;
                }

                $allowedefpids = self::get_child_categoryids($filters['drid']);
                if ($filters['efpid'] > 0 && !in_array($filters['efpid'], $allowedefpids, true)) {
                    $filters['efpid'] = 0;
                }

                $targetcats = $filters['efpid'] > 0 ? [$filters['efpid']] : ($filters['drid'] > 0 ? [$filters['drid']] : $alloweddrids);
                $allowedcourseids = self::get_courseids_under_categories($targetcats);
                break;

            case self::PROFILE_MGMT3:
            default:
                $alloweddrids  = self::get_all_categoryids_by_depth(self::DEPTH_DR);
                $allowedefpids = $filters['drid'] > 0
                    ? self::get_child_categoryids($filters['drid'])
                    : self::get_all_categoryids_by_depth(self::DEPTH_EFP);

                $topcats = [];
                if ($filters['filiereid'] > 0) {
                    $topcats = [$filters['filiereid']];
                } else if ($filters['secteurid'] > 0) {
                    $topcats = [$filters['secteurid']];
                } else if ($filters['efpid'] > 0) {
                    $topcats = [$filters['efpid']];
                } else if ($filters['drid'] > 0) {
                    $topcats = [$filters['drid']];
                }
                $allowedcourseids = empty($topcats)
                    ? self::get_all_non_site_courseids()
                    : self::get_courseids_under_categories($topcats);
                break;
        }

        // Narrow courseids further by sub-category filters when selected.
        // For Secteur and Filiere, resolve all sibling categories sharing the same canonical name
        // within the user's scope so deduplicated dropdowns work across multiple DRs/EFPs.
        if (!empty($allowedcourseids)) {
            $narrowcats = [];
            if ($filters['filiereid'] > 0 && !$locked['filiereid']) {
                $narrowcats = self::expand_equivalent_categoryids($filters['filiereid'], self::DEPTH_FILIERE);
            } else if ($filters['secteurid'] > 0 && !$locked['secteurid']) {
                $narrowcats = self::expand_equivalent_categoryids($filters['secteurid'], self::DEPTH_SECTEUR);
            } else if ($filters['efpid'] > 0 && !$locked['efpid']) {
                $narrowcats = [$filters['efpid']];
            }
            if (!empty($narrowcats)) {
                $subcourses = self::get_courseids_under_categories($narrowcats);
                $allowedcourseids = array_values(array_intersect($allowedcourseids, $subcourses));
            }
            if ($filters['courseid'] > 0) {
                $allowedcourseids = in_array($filters['courseid'], $allowedcourseids, true)
                    ? [$filters['courseid']]
                    : [];
            }
            if ($filters['groupid'] > 0 && !$locked['groupid']) {
                global $DB;
                $gcourse = (int)$DB->get_field('groups', 'courseid', ['id' => $filters['groupid']]);
                if ($gcourse > 0) {
                    $allowedcourseids = in_array($gcourse, $allowedcourseids, true) ? [$gcourse] : [];
                }
            }
            if ($filters['trainerid'] > 0) {
                $tcourses = self::get_trainer_courseids($filters['trainerid']);
                $allowedcourseids = array_values(array_intersect($allowedcourseids, $tcourses));
            }
            if ($filters['studentid'] > 0 && !$locked['studentid']) {
                $scourses = self::get_student_courseids($filters['studentid']);
                $allowedcourseids = array_values(array_intersect($allowedcourseids, $scourses));
            }
        }

        return [
            'profile'           => $profile,
            'filters'           => $filters,
            'locked'            => $locked,
            'allowed_drids'     => $alloweddrids,
            'allowed_efpids'    => $allowedefpids,
            'allowed_courseids' => $allowedcourseids,
            'allowed_userids'   => $alloweduserids,
        ];
    }

    /**
     * Builds cascading dropdown options for the UI filter bar.
     *
     * @param array $scope Output of enforce_scope().
     * @return array
     */
    public static function get_cascade_options(array $scope): array {
        global $DB;

        $f = $scope['filters'];
        $locked = $scope['locked'];

        // 1. DR options.
        $drs = self::fetch_category_options($scope['allowed_drids'], $f['drid']);

        // 2. EFP options.
        $efpids = $f['drid'] > 0
            ? array_values(array_intersect($scope['allowed_efpids'], self::get_child_categoryids($f['drid'])))
            : $scope['allowed_efpids'];
        if (empty($efpids) && !empty($scope['allowed_efpids'])) {
            $efpids = $scope['allowed_efpids'];
        }
        $efps = self::fetch_category_options($efpids, $f['efpid']);

        // 3. Secteur options (deduplicated by canonical name).
        $secteurids = $f['efpid'] > 0
            ? self::get_child_categoryids($f['efpid'])
            : self::get_child_categoryids_for_many($efpids);
        $secteurs = self::fetch_category_options($secteurids, $f['secteurid'], true);

        // 4. Filiere options (deduplicated by canonical name across equivalent secteurs).
        if ($f['secteurid'] > 0) {
            $equivsecteurs = array_values(array_intersect(
                $secteurids,
                self::expand_equivalent_categoryids($f['secteurid'], self::DEPTH_SECTEUR)
            ));
            $filiereids = self::get_child_categoryids_for_many($equivsecteurs);
        } else {
            $filiereids = self::get_child_categoryids_for_many($secteurids);
        }
        $filieres = self::fetch_category_options($filiereids, $f['filiereid'], true);

        // 5. Module (Course) options.
        $modules = [];
        if (!empty($scope['allowed_courseids'])) {
            list($insql, $inparams) = $DB->get_in_or_equal($scope['allowed_courseids'], SQL_PARAMS_NAMED, 'cid');
            $courses = $DB->get_records_select('course', "id $insql", $inparams, 'fullname ASC', 'id, fullname, shortname');
            foreach ($courses as $c) {
                $modules[] = [
                    'id'       => (int)$c->id,
                    'name'     => format_string($c->fullname),
                    'selected' => ((int)$c->id === $f['courseid']),
                ];
            }
        }

        // 6. Groupe options.
        $groupes = [];
        if (!empty($scope['allowed_courseids'])) {
            list($insql, $inparams) = $DB->get_in_or_equal($scope['allowed_courseids'], SQL_PARAMS_NAMED, 'gcid');
            $grps = $DB->get_records_select('groups', "courseid $insql", $inparams, 'name ASC', 'id, name');
            foreach ($grps as $g) {
                $groupes[] = [
                    'id'       => (int)$g->id,
                    'name'     => format_string($g->name),
                    'selected' => ((int)$g->id === $f['groupid']),
                ];
            }
        }

        // 7. Formateur options.
        $formateurs = self::fetch_role_user_options($scope['allowed_courseids'], ['editingteacher', 'teacher'], $f['trainerid']);

        // 8. Stagiaire options.
        $stagiaires = [];
        if (!empty($scope['allowed_userids'])) {
            list($insql, $inparams) = $DB->get_in_or_equal($scope['allowed_userids'], SQL_PARAMS_NAMED, 'suid');
            $users = $DB->get_records_select('user', "id $insql AND deleted = 0", $inparams, 'lastname ASC, firstname ASC',
                'id, firstname, lastname');
            foreach ($users as $u) {
                $stagiaires[] = [
                    'id'       => (int)$u->id,
                    'name'     => fullname($u),
                    'selected' => ((int)$u->id === $f['studentid']),
                ];
            }
        } else {
            $stagiaires = self::fetch_role_user_options($scope['allowed_courseids'], ['student'], $f['studentid'], $f['groupid']);
        }

        return [
            'dr'         => ['options' => $drs, 'locked' => $locked['drid']],
            'efp'        => ['options' => $efps, 'locked' => $locked['efpid']],
            'secteur'    => ['options' => $secteurs, 'locked' => $locked['secteurid']],
            'filiere'    => ['options' => $filieres, 'locked' => $locked['filiereid']],
            'module'     => ['options' => $modules, 'locked' => $locked['courseid']],
            'groupe'     => ['options' => $groupes, 'locked' => $locked['groupid']],
            'formateur'  => ['options' => $formateurs, 'locked' => $locked['trainerid']],
            'stagiaire'  => ['options' => $stagiaires, 'locked' => $locked['studentid']],
        ];
    }

    /**
     * Returns human-readable summary of applied filters (used for PDF and Excel exports).
     *
     * @param array $filters
     * @return array<string, string>
     */
    public static function describe_active_filters(array $filters): array {
        global $DB;

        $summary = [];
        $catmap = [
            'drid'      => get_string('filter_dr', 'local_ofpptdashboard'),
            'efpid'     => get_string('filter_efp', 'local_ofpptdashboard'),
            'secteurid' => get_string('filter_secteur', 'local_ofpptdashboard'),
            'filiereid' => get_string('filter_filiere', 'local_ofpptdashboard'),
        ];

        foreach ($catmap as $key => $label) {
            if (!empty($filters[$key])) {
                $name = $DB->get_field('course_categories', 'name', ['id' => (int)$filters[$key]]);
                $summary[$label] = $name ? format_string($name) : get_string('filter_all', 'local_ofpptdashboard');
            } else {
                $summary[$label] = get_string('filter_all', 'local_ofpptdashboard');
            }
        }

        if (!empty($filters['courseid'])) {
            $cname = $DB->get_field('course', 'fullname', ['id' => (int)$filters['courseid']]);
            $summary[get_string('filter_module', 'local_ofpptdashboard')] = $cname ? format_string($cname) : '-';
        }
        if (!empty($filters['groupid'])) {
            $gname = $DB->get_field('groups', 'name', ['id' => (int)$filters['groupid']]);
            $summary[get_string('filter_groupe', 'local_ofpptdashboard')] = $gname ? format_string($gname) : '-';
        }
        if (!empty($filters['trainerid'])) {
            $u = $DB->get_record('user', ['id' => (int)$filters['trainerid']], 'id, firstname, lastname');
            $summary[get_string('filter_formateur', 'local_ofpptdashboard')] = $u ? fullname($u) : '-';
        }
        if (!empty($filters['studentid'])) {
            $u = $DB->get_record('user', ['id' => (int)$filters['studentid']], 'id, firstname, lastname');
            $summary[get_string('filter_stagiaire', 'local_ofpptdashboard')] = $u ? fullname($u) : '-';
        }

        $summary[get_string('filter_datefrom', 'local_ofpptdashboard')] = userdate($filters['datefrom'], '%d/%m/%Y');
        $summary[get_string('filter_dateto', 'local_ofpptdashboard')]   = userdate($filters['dateto'], '%d/%m/%Y');
        $statuskey = $filters['status'] !== '' ? 'status_' . $filters['status'] : 'status_all';
        $summary[get_string('filter_status', 'local_ofpptdashboard')] = get_string($statuskey, 'local_ofpptdashboard');

        return $summary;
    }

    /**
     * Resolves ancestor DR, EFP, Secteur, Filiere IDs for a list of courses.
     *
     * @param int[] $courseids
     * @return array{drids: int[], efpids: int[], secteurids: int[], filiereids: int[]}
     */
    public static function resolve_ancestors_for_courses(array $courseids): array {
        global $DB;

        $result = ['drids' => [], 'efpids' => [], 'secteurids' => [], 'filiereids' => []];
        if (empty($courseids)) {
            return $result;
        }

        list($insql, $inparams) = $DB->get_in_or_equal($courseids, SQL_PARAMS_NAMED, 'ac');
        $sql = "SELECT DISTINCT cc.id, cc.path
                  FROM {course} c
                  JOIN {course_categories} cc ON cc.id = c.category
                 WHERE c.id $insql";
        $cats = $DB->get_records_sql($sql, $inparams);

        foreach ($cats as $cat) {
            $parts = array_values(array_filter(explode('/', $cat->path)));
            if (isset($parts[0])) {
                $result['drids'][] = (int)$parts[0];
            }
            if (isset($parts[1])) {
                $result['efpids'][] = (int)$parts[1];
            }
            if (isset($parts[2])) {
                $result['secteurids'][] = (int)$parts[2];
            }
            if (isset($parts[3])) {
                $result['filiereids'][] = (int)$parts[3];
            }
        }

        foreach ($result as $k => $vals) {
            $result[$k] = array_values(array_unique($vals));
        }
        return $result;
    }

    /**
     * Returns group IDs a user belongs to within a set of courses.
     *
     * @param int $userid
     * @param int[] $courseids
     * @return int[]
     */
    public static function get_user_groupids(int $userid, array $courseids): array {
        global $DB;
        if (empty($courseids)) {
            return [];
        }
        list($csql, $cparams) = $DB->get_in_or_equal($courseids, SQL_PARAMS_NAMED, 'ug');
        $params = array_merge($cparams, ['userid' => $userid]);
        $sql = "SELECT DISTINCT g.id
                  FROM {groups} g
                  JOIN {groups_members} gm ON gm.groupid = g.id
                 WHERE gm.userid = :userid AND g.courseid $csql
              ORDER BY g.name ASC";
        return array_map('intval', array_keys($DB->get_records_sql($sql, $params)));
    }

    /**
     * Returns all course IDs belonging to any of the given categories or their descendants.
     *
     * @param int[] $categoryids
     * @return int[]
     */
    public static function get_courseids_under_categories(array $categoryids): array {
        global $DB;

        $categoryids = array_values(array_filter(array_map('intval', $categoryids)));
        if (empty($categoryids)) {
            return [];
        }

        list($insql, $inparams) = $DB->get_in_or_equal($categoryids, SQL_PARAMS_NAMED, 'cat');
        $parents = $DB->get_records_select('course_categories', "id $insql", $inparams, '', 'id, path');
        if (empty($parents)) {
            return [];
        }

        $likes = [];
        $params = ['siteid' => SITEID];
        $i = 0;
        foreach ($parents as $p) {
            $i++;
            $likes[] = "(cc.id = :pid{$i} OR " . $DB->sql_like('cc.path', ":ppath{$i}") . ")";
            $params["pid{$i}"]   = (int)$p->id;
            $params["ppath{$i}"] = $DB->sql_like_escape($p->path) . '/%';
        }

        $sql = "SELECT DISTINCT c.id
                  FROM {course} c
                  JOIN {course_categories} cc ON cc.id = c.category
                 WHERE c.id <> :siteid AND (" . implode(' OR ', $likes) . ")";
        return array_map('intval', array_keys($DB->get_records_sql($sql, $params)));
    }

    /**
     * Returns all non-site course IDs.
     *
     * @return int[]
     */
    public static function get_all_non_site_courseids(): array {
        global $DB;
        $records = $DB->get_records_select('course', 'id <> :siteid', ['siteid' => SITEID], '', 'id');
        return array_map('intval', array_keys($records));
    }

    /**
     * Returns all category IDs at a given depth.
     *
     * @param int $depth
     * @return int[]
     */
    public static function get_all_categoryids_by_depth(int $depth): array {
        global $DB;
        $records = $DB->get_records('course_categories', ['depth' => $depth], 'sortorder ASC', 'id');
        return array_map('intval', array_keys($records));
    }

    /**
     * Returns direct child category IDs of a parent category.
     *
     * @param int $parentid
     * @return int[]
     */
    public static function get_child_categoryids(int $parentid): array {
        global $DB;
        if ($parentid <= 0) {
            return [];
        }
        $records = $DB->get_records('course_categories', ['parent' => $parentid], 'sortorder ASC', 'id');
        return array_map('intval', array_keys($records));
    }

    /**
     * Returns direct child category IDs for multiple parents.
     *
     * @param int[] $parentids
     * @return int[]
     */
    public static function get_child_categoryids_for_many(array $parentids): array {
        global $DB;
        $parentids = array_values(array_filter(array_map('intval', $parentids)));
        if (empty($parentids)) {
            return [];
        }
        list($insql, $inparams) = $DB->get_in_or_equal($parentids, SQL_PARAMS_NAMED, 'par');
        $records = $DB->get_records_select('course_categories', "parent $insql", $inparams, 'sortorder ASC', 'id');
        return array_map('intval', array_keys($records));
    }

    /**
     * Returns the parent category ID of a given category.
     *
     * @param int $categoryid
     * @return int
     */
    public static function get_parent_categoryid(int $categoryid): int {
        global $DB;
        if ($categoryid <= 0) {
            return 0;
        }
        return (int)$DB->get_field('course_categories', 'parent', ['id' => $categoryid]);
    }

    /**
     * Expands a category ID to all category IDs at the same depth sharing the same canonical name.
     *
     * @param int $categoryid
     * @param int $depth
     * @return int[]
     */
    public static function expand_equivalent_categoryids(int $categoryid, int $depth): array {
        global $DB;
        $name = $DB->get_field('course_categories', 'name', ['id' => $categoryid]);
        if (!$name) {
            return [$categoryid];
        }
        $target = \core_text::strtolower(trim($name));
        $candidates = $DB->get_records('course_categories', ['depth' => $depth], '', 'id, name');
        $matched = [];
        foreach ($candidates as $c) {
            if (\core_text::strtolower(trim($c->name)) === $target) {
                $matched[] = (int)$c->id;
            }
        }
        return !empty($matched) ? $matched : [$categoryid];
    }

    /**
     * Fetches formatted options for a list of category IDs (optionally deduplicated by name).
     *
     * @param int[] $catids
     * @param int $selectedid
     * @param bool $deduplicate
     * @return array
     */
    private static function fetch_category_options(array $catids, int $selectedid, bool $deduplicate = false): array {
        global $DB;
        $catids = array_values(array_filter(array_map('intval', $catids)));
        if (empty($catids)) {
            return [];
        }
        list($insql, $inparams) = $DB->get_in_or_equal($catids, SQL_PARAMS_NAMED, 'optcat');
        $records = $DB->get_records_select('course_categories', "id $insql", $inparams, 'name ASC, id ASC', 'id, name');
        $selectedname = '';
        if ($deduplicate && $selectedid > 0 && isset($records[$selectedid])) {
            $selectedname = \core_text::strtolower(trim($records[$selectedid]->name));
        }

        $options = [];
        $seen = [];
        foreach ($records as $r) {
            $norm = \core_text::strtolower(trim($r->name));
            if ($deduplicate && isset($seen[$norm])) {
                continue;
            }
            $seen[$norm] = true;
            $options[] = [
                'id'       => (int)$r->id,
                'name'     => format_string($r->name),
                'selected' => $deduplicate && $selectedname !== ''
                    ? ($norm === $selectedname)
                    : ((int)$r->id === $selectedid),
            ];
        }
        return $options;
    }

    /**
     * Fetches users holding specific roles in a list of courses (optionally filtered by group).
     *
     * @param int[] $courseids
     * @param string[] $roleshortnames
     * @param int $selectedid
     * @param int $groupid
     * @return array
     */
    private static function fetch_role_user_options(array $courseids, array $roleshortnames, int $selectedid, int $groupid = 0): array {
        global $DB;
        if (empty($courseids)) {
            return [];
        }

        list($csql, $cparams) = $DB->get_in_or_equal($courseids, SQL_PARAMS_NAMED, 'rcid');
        list($rsql, $rparams) = $DB->get_in_or_equal($roleshortnames, SQL_PARAMS_NAMED, 'rshort');

        $groupjoin = '';
        $params = array_merge($cparams, $rparams, ['ctxlevel' => CONTEXT_COURSE]);
        if ($groupid > 0) {
            $groupjoin = "JOIN {groups_members} gm ON gm.userid = u.id AND gm.groupid = :groupid";
            $params['groupid'] = $groupid;
        }

        $sql = "SELECT DISTINCT u.id, u.firstname, u.lastname
                  FROM {user} u
                  JOIN {role_assignments} ra ON ra.userid = u.id
                  JOIN {role} r ON r.id = ra.roleid AND r.shortname $rsql
                  JOIN {context} ctx ON ctx.id = ra.contextid AND ctx.contextlevel = :ctxlevel
                  $groupjoin
                 WHERE ctx.instanceid $csql
                   AND u.deleted = 0
                   AND u.suspended = 0
              ORDER BY u.lastname ASC, u.firstname ASC";
        $users = $DB->get_records_sql($sql, $params, 0, 500);

        $options = [];
        foreach ($users as $u) {
            $options[] = [
                'id'       => (int)$u->id,
                'name'     => fullname($u),
                'selected' => ((int)$u->id === $selectedid),
            ];
        }
        return $options;
    }

    /**
     * Sanitizes the status filter value.
     *
     * @param string $status
     * @return string
     */
    private static function sanitize_status(string $status): string {
        $allowed = ['', 'acheve', 'en_cours', 'non_commence', 'en_difficulte'];
        return in_array($status, $allowed, true) ? $status : '';
    }
}
