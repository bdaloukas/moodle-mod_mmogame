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
 * This file is the IRT analysis to the mmogame module.
 *
 * @package    mod_mmogame
 * @copyright  2024 Vasilis Daloukas
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

global $CFG, $DB, $PAGE;

$id = required_param('id', PARAM_INT); // Is mmoGame Module ID.

if (! $cm = get_coursemodule_from_id('mmogame', $id)) {
    throw new moodle_exception('invalidcoursemoduleid', 'error', '', null, $id);
}
if (! $course = $DB->get_record('course', ['id' => $cm->course])) {
    throw new moodle_exception('coursemisconf', 'error', '', $cm->course);
}
if (! $mmogame = $DB->get_record('mmogame', ['id' => $cm->instance])) {
    throw new moodle_exception('invalidcoursemoduleid', 'error', '', $cm->instance);
}

// Enforce module visibility and report capability before reading or creating IRT records.
require_login($course, false, $cm);
$context = \mod_mmogame\local\legacy_access::require_report_context($cm);
$provider = \mod_mmogame\local\type_registry::get($mmogame->type);
if (!$provider instanceof \mod_mmogame\local\irt_provider || !$provider->supports_irt($mmogame)) {
    throw new moodle_exception('irtunsupported', 'mod_mmogame');
}
if (optional_param('recompute', 0, PARAM_INT)) {
    require_capability('mod/mmogame:manage', $context);
    require_sesskey();
}

require_once($CFG->libdir . '/tablelib.php');

use core\notification;
use mod_mmogame\local\database\mmogame_database_moodle;
use mod_mmogame\local\irt\mmogame_irt_1pl;
use mod_mmogame\local\irt\report_filter;
use mod_mmogame\local\legacy_access;
use mod_mmogame\local\mmogame;

$mmogame = legacy_access::with_page_game((int)$cm->id, static fn(mmogame $game): mmogame => $game);
if ($mmogame->get_rgame()->qbank !== 'moodlequestion') {
    throw new moodle_exception('irtunsupported', 'mod_mmogame');
}

// Initialize $PAGE, compute blocks.
$PAGE->set_url('/mod/mmogame/irt.php', ['id' => $cm->id]);
$PAGE->set_context($context);

mmogame_irt($mmogame, $context);

/**
 * Computes IRT.
 *
 * @param mmogame $mmogame
 * @param context $context
 * @return void
 * @throws \core\exception\coding_exception
 * @throws coding_exception
 * @throws dml_exception
 * @throws moodle_exception
 */
function mmogame_irt(mmogame $mmogame, context $context): void {
    global $DB, $USER, $PAGE;
    $recompute = optional_param('recompute', 0, PARAM_INT);
    $wheresnippet = optional_param('wheresnippet', '', PARAM_RAW_TRIMMED);
    $filter = '';
    if ($recompute) {
        require_capability('mod/mmogame:manage', $context);
        require_sesskey();
        if (!data_submitted()) {
            throw new moodle_exception('invalidfilter', 'mod_mmogame');
        }
        $filterparams = [];
        try {
            $safewhere = report_filter::compile($wheresnippet, $filterparams);
        } catch (moodle_exception $e) {
            notification::error(get_string('invalidfilter', 'mod_mmogame'));
            redirect($PAGE->url);
        }
        legacy_access::with_game_lock($mmogame->get_id(), static function () use (
            $DB,
            $USER,
            $mmogame,
            $context,
            $wheresnippet,
            $safewhere,
            $filterparams
        ): void {
            $game = mmogame::create(new mmogame_database_moodle(), $mmogame->get_id());
            if (
                !$game || $game->get_numgame() !== $mmogame->get_numgame() ||
                $game->get_rgame()->qbank !== 'moodlequestion'
            ) {
                throw new moodle_exception('irtunsupported', 'mod_mmogame');
            }
            $responses = $mapqueries = $mapusers = [];
            $provider = \mod_mmogame\local\type_registry::get($game->get_type());
            if (!$provider instanceof \mod_mmogame\local\irt_provider || !$provider->supports_irt($game->get_rgame())) {
                throw new moodle_exception('irtunsupported', 'mod_mmogame');
            }
            $provider->read_irt($game, $context, $responses, $mapqueries, $mapusers, $safewhere, $filterparams);
            $irtq = $irtu = [];
            mmogame_irt_1pl::compute($responses, count($mapqueries), $irtq, $irtu);
            $transaction = $DB->start_delegated_transaction();
            try {
                $savedfilter = '';
                $keyid = mmogame_irt_1pl::keyid($game, $savedfilter, (int)$USER->id);
                mmogame_irt_1pl::save($game->get_db(), $keyid, $wheresnippet, $irtq, $irtu, $mapqueries, $mapusers);
                $transaction->allow_commit();
            } catch (Throwable $e) {
                $transaction->rollback($e);
            }
        });
        notification::success(get_string('irtrecomputed', 'mod_mmogame'));
        redirect($PAGE->url);
    }

    $keyid = mmogame_irt_1pl::keyid($mmogame, $filter, (int)$USER->id, false);
    $download = optional_param('download', '', PARAM_ALPHA);
    if ($download !== '' && !array_key_exists($download, core_plugin_manager::instance()->get_enabled_plugins('dataformat'))) {
        throw new moodle_exception('invalidfilter', 'mod_mmogame');
    }
    $view = optional_param('view', 'items', PARAM_ALPHA);
    if (!in_array($view, ['items', 'persons'], true)) {
        throw new moodle_exception('invalidfilter', 'mod_mmogame');
    }
    $PAGE->set_url(new moodle_url($PAGE->url, ['view' => $view]));
    if ($download === '') {
        mmogame_irt_begin_page(get_string('pluginname', 'mod_mmogame'), $mmogame, $context, $filter);
        echo html_writer::link(new moodle_url($PAGE->url, ['view' => 'items']), 'Items (b)');
        echo ' | ';
        echo html_writer::link(new moodle_url($PAGE->url, ['view' => 'persons']), 'Persons (θ)');
        if ($keyid && (int)$DB->get_field('mmogame_as_irt_key', 'removedpersons', ['id' => $keyid]) > 0) {
            echo html_writer::tag('p', get_string('irthistoricalredaction', 'mod_mmogame'));
        }
    }
    if ($view === 'items') {
        mmogame_irt_print_b_moodle($keyid, $download);
    } else {
        mmogame_irt_print_theta_moodle($keyid, $download);
    }
    if ($download !== '') {
        return;
    }

    mmogame_irt_end_page();
}

/**
 * Begin page
 *
 * @param string $pagetitle
 * @param mmogame $mmogame
 * @param context $context
 * @param ?string $filter
 * @return void
 * @throws \core\exception\coding_exception
 * @throws coding_exception
 */
function mmogame_irt_begin_page(string $pagetitle, mmogame $mmogame, context $context, ?string $filter): void {
    global $PAGE, $OUTPUT;
    $PAGE->set_pagelayout('report');
    $PAGE->set_title($pagetitle);
    $PAGE->set_heading($pagetitle);
    echo $OUTPUT->header();

    if (!has_capability('mod/mmogame:manage', $context)) {
        return;
    }
    echo html_writer::tag('button', 'recompute', [
        'type' => 'button',
        'class' => 'btn btn-primary',
        'id' => 'toggle-recompute',
    ]);

    // Hidden inline form (shows on button click).
    echo html_writer::start_div('irt-inline-form mt-3', ['id' => 'irt-recompute-form', 'style' => 'display:none;']);
    echo html_writer::start_tag('form', ['method' => 'post', 'action' => $PAGE->url]);

    echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]);
    echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'recompute', 'value' => 1]);

    echo html_writer::start_div('form-group mb-2');
    echo html_writer::tag('label', get_string('irtfilter', 'mod_mmogame'), ['for' => 'id_wheresnippet']);
    echo html_writer::tag(
        'textarea',
        s($filter),
        ['id' => 'id_wheresnippet', 'name' => 'wheresnippet', 'rows' => 3, 'class' => 'form-control',
            'placeholder' => 'a.mmogameid = ' . $mmogame->get_id() . ' AND a.numgame=' . $mmogame->get_numgame()]
    );
    echo html_writer::tag('small', get_string('irtfilterhelp', 'mod_mmogame'), ['class' => 'form-text text-muted']);
    echo html_writer::end_div();

    echo html_writer::start_div('mt-2');
    echo html_writer::tag('button', 'recompute', ['type' => 'submit', 'class' => 'btn btn-primary']);
    echo html_writer::tag(
        'button',
        get_string('cancel'),
        ['type' => 'button', 'class' => 'btn btn-secondary', 'id' => 'cancel-recompute']
    );
    echo html_writer::end_div();

    echo html_writer::end_tag('form');
    echo html_writer::end_div();
    echo "
<script>
    (function() {
        let toggleBtn = document.getElementById('toggle-recompute');
        let panel     = document.getElementById('irt-recompute-form');
        let cancelBtn = document.getElementById('cancel-recompute');

        if (!toggleBtn || !panel) return;

        function show()  { panel.style.display = 'block'; }
        function hide()  { panel.style.display = 'none'; }
        function toggle(){ panel.style.display = (panel.style.display === 'none' || panel.style.display === '') ?
            'block' : 'none'; }

        toggleBtn.addEventListener('click', toggle);
        if (cancelBtn) cancelBtn.addEventListener('click', hide);
    })();
</script>";
}

/**
 * End page
 *
 * @package mod_mmogame
 *
 * @return void
 */
function mmogame_irt_end_page(): void {
    global $OUTPUT;
    echo $OUTPUT->footer();
}

/**
 * Shows tables + exports Moodle-style
 *
 * @package mod_mmogame
 *
 * @param int $keyid
 * @param ?string $download
 * @throws coding_exception
 * @throws dml_exception
 */
function mmogame_irt_print_b_moodle(int $keyid, ?string $download): void {
    global $DB, $PAGE;

    $table = new flexible_table('mmogame-b-table');
    $table->define_baseurl($PAGE->url);

    $sort = 'position ASC, id ASC';

    $recs = $keyid > 0 ? $DB->get_records_select('mmogame_as_irt_queries', 'keyid=?', [$keyid], $sort) : [];
    $columns = ['num', 'name', 'questiontext', 'b', 'b_rt', 'se', 'infit', 'std_infit', 'outfit',
        'std_outfit', 'corrects', 'wrongs', 'nulls', 'queries', 'percent'];
    $headers = ['#', 'Name', 'Question', 'b', 'Online (b)', 'SE', 'Infit MNSQ', 'Std.Infit', 'Outfit MNSQ',
        'Std.Outfit', 'Corrects', 'Wrongs', 'Nulls', 'Queries', 'Percent %'];

    $table->define_columns($columns);
    $table->define_headers($headers);

    $table->is_downloadable(true);
    $redacted = $keyid && (int)$DB->get_field('mmogame_as_irt_key', 'removedpersons', ['id' => $keyid]) > 0;
    $table->is_downloading($download, $redacted ? 'items_b_historical' : 'items_b', 'Items (b)');
    $table->setup();

    $i = 1;
    foreach ($recs as $rec) {
        $table->add_data([
            $i++,
            s($rec->name ?? ''),
            s($rec->querytext ?? ''),
            is_null($rec->b) ? '' : format_float($rec->b, 2),
            isset($rec->b_online) ? format_float($rec->b_online, 2) : '',
            is_null($rec->seb) ? '' : format_float($rec->seb, 2),
            is_null($rec->infit) ? '' : format_float($rec->infit, 2),
            is_null($rec->std_infit) ? '' : format_float($rec->std_infit, 2),
            is_null($rec->outfit) ? '' : format_float($rec->outfit, 2),
            is_null($rec->std_outfit) ? '' : format_float($rec->std_outfit, 2),
            $rec->corrects ?? '',
            $rec->wrongs ?? '',
            $rec->nulls ?? '',
            (int)$rec->corrects + (int)$rec->wrongs,
            $rec->percent ?? '',
        ]);
    }

    // Render HTML or stream data to a file (as specified by ?download=csv|xlsx|...).
    $table->finish_output();
}

/**
 * Shows theta
 *
 * @package mod_mmogame
 *
 * @param int $keyid
 * @param string|null $download
 * @throws coding_exception
 * @throws dml_exception
 */
function mmogame_irt_print_theta_moodle(int $keyid, ?string $download): void {
    global $DB, $PAGE;

    $table = new flexible_table('mmogame-theta-table');
    $table->define_baseurl($PAGE->url);

    $columns = ['s_num', 's_mmogameid', 's_numgame', 's_auserid', 's_theta', 's_theta_rt',
        's_corrects', 's_wrongs', 's_nulls', 's_queries', 's_percent'];
    $headers = ['#', 'mmogameid', 'numgame', 'auserid', 'theta', 'Online theta',
        'Corrects', 'Wrongs', 'Nulls', 'Queries', 'Percent %'];

    $table->define_columns($columns);
    $table->define_headers($headers);

    $table->is_downloadable(true);
    $redacted = $keyid && (int)$DB->get_field('mmogame_as_irt_key', 'removedpersons', ['id' => $keyid]) > 0;
    $table->is_downloading($download, $redacted ? 'persons_theta_historical' : 'persons_theta', 'Persons (θ)');
    $table->setup();

    $sort = 'position ASC, id ASC';
    $recs = $keyid > 0 ? $DB->get_records_select('mmogame_as_irt_ausers', 'keyid=?', [$keyid], $sort) : [];

    $i = 1;
    foreach ($recs as $rec) {
        $table->add_data([
            $i++,
            s($rec->mmogameid ?? ''),
            s($rec->numgame ?? ''),
            s($rec->auserid ?? ''),
            is_null($rec->theta) ? '' : format_float($rec->theta, 2),
            is_null($rec->theta_online) ? '' : format_float($rec->theta_online, 2),
            $rec->corrects ?? '',
            $rec->wrongs ?? '',
            $rec->nulls ?? '',
            $rec->queries ?? '',
            is_null($rec->percent) ? '' : format_float($rec->percent, 2),
        ]);
    }

    $table->finish_output();
}
