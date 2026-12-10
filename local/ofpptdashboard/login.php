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
 * Branded OLMS OFPPT authentication gateway for local_ofpptdashboard.
 *
 * Delegates credential verification to Moodle's native authentication
 * (authenticate_user_login / complete_user_login) with full CSRF protection
 * and automatic redirection to the user's scoped OFPPT dashboard.
 *
 * @package    local_ofpptdashboard
 * @copyright  2026 OFPPT
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

$dashboardurl = new moodle_url('/local/ofpptdashboard/index.php');

// Already authenticated -> redirect directly to dashboard.
if (isloggedin() && !isguestuser()) {
    redirect($dashboardurl);
}

$PAGE->set_context(context_system::instance());
$PAGE->set_url(new moodle_url('/local/ofpptdashboard/login.php'));
$PAGE->set_pagelayout('login');
$PAGE->set_title(get_string('dashboardtitle', 'local_ofpptdashboard'));

$errormsg = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_sesskey();
    $username = trim(required_param('username', PARAM_RAW));
    $password = required_param('password', PARAM_RAW);

    $failurereason = null;
    $user = authenticate_user_login($username, $password, false, $failurereason);
    if ($user) {
        complete_user_login($user);
        redirect($dashboardurl);
    } else {
        $errormsg = get_string('invalidlogin');
    }
}

$logoofppt = (new moodle_url('/local/ofpptdashboard/pix/logo_ofppt.jpg'))->out(false);
$logodpa   = (new moodle_url('/local/ofpptdashboard/pix/logo_dpa.png'))->out(false);
echo $OUTPUT->header();
?>
<div class="container py-5" style="max-width: 480px;">
    <div class="card shadow-lg border-0" style="border-radius: 0.9rem; overflow: hidden;">
        <div class="card-header text-white py-3 px-4" style="background: linear-gradient(135deg, #0b1f38 0%, #003366 60%, #007a3d 100%); border-bottom: 4px solid #f07d00;">
            <div class="d-flex justify-content-between align-items-center mb-2">
                <img src="<?php echo s($logoofppt); ?>" alt="OFPPT" style="width:56px;height:56px;border-radius:50%;background:#fff;padding:2px;object-fit:cover;">
                <img src="<?php echo s($logodpa); ?>" alt="DPA DataProtech" style="height:38px;background:#fff;border-radius:0.45rem;padding:4px 8px;object-fit:contain;">
            </div>
            <h4 class="mb-1 text-white font-weight-bold text-center">OLMS — OFPPT</h4>
            <div class="small text-center"><?php echo s(get_string('dashboardtitle', 'local_ofpptdashboard')); ?></div>
        </div>
        <div class="card-body p-4">
            <?php if ($errormsg !== ''): ?>
                <div class="alert alert-danger py-2 small" role="alert"><?php echo s($errormsg); ?></div>
            <?php endif; ?>
            <form method="post" action="<?php echo s($PAGE->url->out(false)); ?>" autocomplete="on">
                <input type="hidden" name="sesskey" value="<?php echo sesskey(); ?>">
                <div class="form-group mb-3">
                    <label for="ofppt-username" class="font-weight-bold small"><?php echo s(get_string('username')); ?></label>
                    <input type="text" id="ofppt-username" name="username" class="form-control" required autofocus>
                </div>
                <div class="form-group mb-3">
                    <label for="ofppt-password" class="font-weight-bold small"><?php echo s(get_string('password')); ?></label>
                    <input type="password" id="ofppt-password" name="password" class="form-control" required>
                </div>
                <button type="submit" class="btn btn-primary btn-block w-100 font-weight-bold">
                    <?php echo s(get_string('login')); ?>
                </button>
            </form>
            <div class="text-center mt-3">
                <a href="<?php echo s((new moodle_url('/login/forgot_password.php'))->out(false)); ?>" class="small text-muted">
                    <?php echo s(get_string('forgotten')); ?>
                </a>
            </div>
        </div>
    </div>
</div>
<?php
echo $OUTPUT->footer();
