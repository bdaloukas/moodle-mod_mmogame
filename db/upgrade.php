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
//
// Sometimes, changes between versions involve
// alterations to database structures and other
// major things that may break installations.
//
// The upgrade function in this file will attempt
// to perform all the necessary actions to upgrade
// your older installation to the current version.
//
// If there's something it cannot do itself, it
// will tell you what you need to do.
//
// The commands in here will all be database-neutral,
// using the methods of database_manager class
//
// Please do not forget to use upgrade_set_timeout()
// before any action that may take longer time to finish.

/**
 * This file keeps track of upgrades to the MMOGame module
 *
 * @package    mod_mmogame
 * @copyright  2024 Vasilis Daloukas
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Removes table mmogame_aa_instances
 *
 * @param database_manager $dbman
 * @return void
 * @throws ddl_exception
 * @throws ddl_table_missing_exception
 * @throws dml_exception
 */
function mmogame_remove_table_instances(database_manager $dbman): void {
    global $DB;

    $table = new xmldb_table('mmogame');
    $field = new xmldb_field('old_ginstanceid', XMLDB_TYPE_INTEGER, '1', XMLDB_UNSIGNED, XMLDB_NOTNULL, null, '0');

    if (!$dbman->field_exists($table, $field)) {
        $dbman->add_field($table, $field);
    }

    $mmogames = $DB->get_records_select('mmogame', "(type IS NULL OR type='') AND (model IS NULL OR model='')");
    foreach ($mmogames as $mmogame) {
        $sql = "SELECT * FROM {mmogame_aa_instances} i
            WHERE mmogameid = ? AND NOT EXISTS (SELECT * FROM {mmogame} m WHERE m.old_ginstanceid=i.id)";
        $instances = $DB->get_records_sql($sql, [$mmogame->id]);

        foreach ($instances as $instance) {
            $new = new stdClass();
            $new->name = $instance->name;
            $new->course = $mmogame->course;
            $new->intro = $mmogame->intro;
            $new->introformat = $mmogame->introformat;
            $new->qbank = $mmogame->qbank;
            $new->qbankparams = $mmogame->qbankparams;
            $new->typeparams = $mmogame->typeparams;
            $new->modelparams = $mmogame->modelparams;
            $new->usemultichoice = $mmogame->usemultichoice;
            $new->usershortanswer = $mmogame->useshortanswer;
            $new->enablejson = 1;
            $new->numgame = $mmogame->numgame;
            $new->type = $instance->type;
            $new->model = $instance->model;
            $new->kinduser = $instance->kinduser !== null ? $instance->kinduser : 'moodle1';
            $new->old_ginstanceid = $instance->id;
            $new->id = $DB->insert_record('mmogame', $new);

            $tables = ['mmogame_aa_grades', 'mmogame_aa_grades', 'mmogame_aa_states', 'mmogame_aa_stats', 'mmogame_am_aduel_pairs',
                'mmogame_quiz_attempts', 'mmogame_quiz_log_attempts', 'mmogame_quiz_log_confirm'];
            foreach ($tables as $table) {
                $DB->set_field($table, 'mmogameid', $new->id, ['mmogameid' => $mmogame->id, 'ginstanceid' => $instance->id]);
            }
        }
    }
}

/**
 * Upgrades database
 *
 * @param int $oldversion
 * @return bool
 * @throws ddl_change_structure_exception
 * @throws ddl_exception
 * @throws ddl_field_missing_exception
 * @throws ddl_table_missing_exception
 */
function xmldb_mmogame_upgrade(int $oldversion): bool {
    global $DB;

    $dbman = $DB->get_manager();

    if ($oldversion < ($ver = 2024102602)) {
        $table = new xmldb_table('mmogame_aa_grades');
        $field = new xmldb_field('history');

        if ($dbman->field_exists($table, $field)) {
            $dbman->drop_field($table, $field);
        }

        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2024102700)) {
        $table = new xmldb_table('mmogame_aa_grades');
        $field = new xmldb_field('historyscore');

        if ($dbman->field_exists($table, $field)) {
            $dbman->drop_field($table, $field);
        }

        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2024102800)) {
        // Define field numgame to be added to mmogame.
        $table = new xmldb_table('mmogame');
        $field = new xmldb_field('numgame', XMLDB_TYPE_INTEGER, '10', XMLDB_UNSIGNED);

        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2024102803)) {
        // Define field type to be added to mmogame.
        $table = new xmldb_table('mmogame');
        $field = new xmldb_field('type', XMLDB_TYPE_CHAR, '30', null, XMLDB_NOTNULL);

        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2024102804)) {
        // Define field type to be added to mmogame.
        $table = new xmldb_table('mmogame');
        $field = new xmldb_field('model', XMLDB_TYPE_CHAR, '30', null, XMLDB_NOTNULL);

        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2024102805)) {
        // Define field kinduser to be added to mmogame.
        $table = new xmldb_table('mmogame');
        $field = new xmldb_field('kinduser', XMLDB_TYPE_CHAR, '10', null, XMLDB_NOTNULL);

        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2024102820)) {
        $table = new xmldb_table('mmogame_aa_users_code');
        $index = new xmldb_index('ginstanceidcode', XMLDB_INDEX_UNIQUE, ['ginstanceid', 'code']);

        if ($dbman->index_exists($table, $index)) {
            $dbman->drop_index($table, $index);
        }

        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2024102821)) {
        $table = new xmldb_table('mmogame_aa_users_code');
        $field = new xmldb_field('ginstanceid');

        if ($dbman->field_exists($table, $field)) {
            $dbman->drop_field($table, $field);
        }

        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2024102900)) {
        $table = new xmldb_table('mmogame_aa_grades');
        $index = new xmldb_index('ginstanceidnumgameauserid', XMLDB_INDEX_UNIQUE, ['ginstanceid', 'numgame', 'auserid']);

        if ($dbman->index_exists($table, $index)) {
            $dbman->drop_index($table, $index);
        }

        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2024102901)) {
        mmogame_remove_table_instances($dbman);
        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2024102902)) {
        $table = new xmldb_table('mmogame_aa_grades');
        $index = new xmldb_index('mmogameidnumgameauserid', XMLDB_INDEX_UNIQUE, ['mmogameid', 'numgame', 'auserid']);

        if (!$DB->get_manager()->index_exists($table, $index)) {
            $DB->get_manager()->add_index($table, $index);
        }

        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2024102903)) {
        $table = new xmldb_table('mmogame_aa_grades');
        $index = new xmldb_index('ginstancenumgameavatarid', XMLDB_INDEX_NOTUNIQUE, ['ginstanceid', 'numgame', 'avatarid']);

        if ($dbman->index_exists($table, $index)) {
            $dbman->drop_index($table, $index);
        }

        $table = new xmldb_table('mmogame_aa_grades');
        $field = new xmldb_field('ginstanceid');

        if ($dbman->field_exists($table, $field)) {
            $dbman->drop_field($table, $field);
        }

        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2024102904)) {
        $table = new xmldb_table('mmogame_aa_stats');
        $index = new xmldb_index('index_unique', XMLDB_INDEX_UNIQUE, ['ginstanceid', 'numgame', 'queryid', 'auserid', 'teamid']);

        if ($dbman->index_exists($table, $index)) {
            $dbman->drop_index($table, $index);
        }

        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2024102905)) {
        $table = new xmldb_table('mmogame_aa_stats');
        $index = new xmldb_index('index_unique', XMLDB_INDEX_UNIQUE, ['mmogameid', 'numgame', 'queryid', 'auserid', 'teamid']);

        if (!$DB->get_manager()->index_exists($table, $index)) {
            $DB->get_manager()->add_index($table, $index);
        }

        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2024102906)) {
        $table = new xmldb_table('mmogame_aa_stats');
        $index = new xmldb_index('mdl_mmogaastat_mmonumqueau_uix', XMLDB_INDEX_UNIQUE, ['ginstanceid', 'numgame']);

        if ($dbman->index_exists($table, $index)) {
            $dbman->drop_index($table, $index);
        }

        $field = new xmldb_field('ginstanceid');

        if ($dbman->field_exists($table, $field)) {
            $dbman->drop_field($table, $field);
        }

        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2024102907)) {
        $table = new xmldb_table('mmogame_aa_states');
        $index = new xmldb_index('mdl_mmogamargu_ginnum_uix', XMLDB_INDEX_UNIQUE, ['ginstanceid', 'numgame']);

        if ($dbman->index_exists($table, $index)) {
            $dbman->drop_index($table, $index);
        }

        $table = new xmldb_table('mmogame_aa_states');
        $field = new xmldb_field('ginstanceid');

        if ($dbman->field_exists($table, $field)) {
            $dbman->drop_field($table, $field);
        }

        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2024102908)) {
        $table = new xmldb_table('mmogame_am_aduel_pairs');
        $index = new xmldb_index(
            'ginstanceidnumgameauserid1isclosed1timestart1',
            XMLDB_INDEX_NOTUNIQUE,
            ['ginstanceid', 'numgame', 'auserid1', 'isclosed1', 'timestart1']
        );

        if ($dbman->index_exists($table, $index)) {
            $dbman->drop_index($table, $index);
        }

        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2024102909)) {
        $table = new xmldb_table('mmogame_am_aduel_pairs');
        $index = new xmldb_index(
            'mmogameidnumgameauserid1isclosed1timestart1',
            XMLDB_INDEX_NOTUNIQUE,
            ['mmogameid', 'numgame', 'auserid1', 'isclosed1', 'timestart1']
        );

        if (!$DB->get_manager()->index_exists($table, $index)) {
            $DB->get_manager()->add_index($table, $index);
        }

        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2024102910)) {
        $table = new xmldb_table('mmogame_am_aduel_pairs');
        $index = new xmldb_index(
            'ginstanceidnumgameauserid2isclosed2timestart2',
            XMLDB_INDEX_NOTUNIQUE,
            ['ginstanceid', 'numgame', 'auserid2', 'isclosed2', 'timestart2']
        );

        if ($dbman->index_exists($table, $index)) {
            $dbman->drop_index($table, $index);
        }

        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2024102911)) {
        $table = new xmldb_table('mmogame_am_aduel_pairs');
        $index = new xmldb_index(
            'mmogameididnumgameauserid2isclosed2timestart2',
            XMLDB_INDEX_NOTUNIQUE,
            ['mmogameid', 'numgame', 'auserid2', 'isclosed2', 'timestart2']
        );

        if (!$DB->get_manager()->index_exists($table, $index)) {
            $DB->get_manager()->add_index($table, $index);
        }

        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2024102912)) {
        // Define field enabled to be added to mmogame.
        $table = new xmldb_table('mmogame');
        $field = new xmldb_field('enabled', XMLDB_TYPE_INTEGER, '1', XMLDB_UNSIGNED, XMLDB_NOTNULL, null, '1');

        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2024102915)) {
        // Define field numgame to be added to mmogame.
        $table = new xmldb_table('mmogame');
        $field = new xmldb_field('striptags', XMLDB_TYPE_INTEGER, '1', XMLDB_UNSIGNED, XMLDB_NOTNULL, null, '0');

        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2024102930)) {
        // Define field pin to be added to mmogame.
        $table = new xmldb_table('mmogame');
        $field = new xmldb_field('pin', XMLDB_TYPE_INTEGER, '10', XMLDB_UNSIGNED, XMLDB_NOTNULL, null, '0');

        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2024102931)) {
        $table = new xmldb_table('mmogame_aa_instances');
        if ($dbman->table_exists($table)) {
            $mmogames = $DB->get_records('mmogame');
            foreach ($mmogames as $mmogame) {
                $recs = $DB->get_records_select('mmogame_aa_instances', 'mmogameid=?', [$mmogame->id], 'id', '*', 0, 1);
                foreach ($recs as $rec) {
                    $updrec = new stdClass();
                    $updrec->id = $mmogame->id;
                    $updrec->type = $rec->type;
                    $updrec->model = $rec->model;
                    $updrec->kinduser = $rec->kinduser !== null ? $rec->kinduser : 'moodle';
                    $updrec->enabled = $rec->enabled;
                    $updrec->pin = $rec->pin;
                    $updrec->striptags = $rec->striptags;
                    $DB->update_record('mmogame', $updrec);
                }
            }
        }
        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2024102932)) {
        $table = new xmldb_table('mmogame_aa_instances');

        if ($dbman->table_exists($table)) {
            $dbman->drop_table($table);
        }
        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2024102933)) {
        $table = new xmldb_table('mmogame_am_aduel_pairs');
        $field = new xmldb_field('ginstanceid');

        if ($dbman->field_exists($table, $field)) {
            $dbman->drop_field($table, $field);
        }

        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2024103100)) {
        $table = new xmldb_table('mmogame');
        $field = new xmldb_field('typeparams');

        if ($dbman->field_exists($table, $field)) {
            $dbman->drop_field($table, $field);
        }

        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2024110905)) {
        $table = new xmldb_table('mmogame');
        $field = new xmldb_field('grade');

        if ($dbman->field_exists($table, $field)) {
            $dbman->drop_field($table, $field);
        }

        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2024110908)) {
        $table = new xmldb_table('mmogame');
        $field = new xmldb_field('decimalpoints');

        if ($dbman->field_exists($table, $field)) {
            $dbman->drop_field($table, $field);
        }

        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2024110909)) {
        $table = new xmldb_table('mmogame');
        $field = new xmldb_field('completionpass');

        if ($dbman->field_exists($table, $field)) {
            $dbman->drop_field($table, $field);
        }

        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2024110910)) {
        $table = new xmldb_table('mmogame');
        $field = new xmldb_field('casesensitive');

        if ($dbman->field_exists($table, $field)) {
            $dbman->drop_field($table, $field);
        }

        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2024110912)) {
        $table = new xmldb_table('mmogame');
        $field = new xmldb_field('enablejson');

        if ($dbman->field_exists($table, $field)) {
            $dbman->drop_field($table, $field);
        }

        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2024110913)) {
        $table = new xmldb_table('mmogame');
        $field = new xmldb_field('timeopen');

        if ($dbman->field_exists($table, $field)) {
            $dbman->drop_field($table, $field);
        }

        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2024110914)) {
        $table = new xmldb_table('mmogame');
        $field = new xmldb_field('timeclose');

        if ($dbman->field_exists($table, $field)) {
            $dbman->drop_field($table, $field);
        }

        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2024110915)) {
        $table = new xmldb_table('mmogame');
        $field = new xmldb_field('timelimit');

        if ($dbman->field_exists($table, $field)) {
            $dbman->drop_field($table, $field);
        }

        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2024110916)) {
        $table = new xmldb_table('mmogame_am_aduel_pairs');
        $field = new xmldb_field('intro');

        if ($dbman->field_exists($table, $field)) {
            $dbman->drop_field($table, $field);
        }

        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2024111903)) {
        $table = new xmldb_table('mmogame_aa_stats');
        $index = new xmldb_index(
            'index_unique',
            XMLDB_INDEX_UNIQUE,
            ['mmogameid', 'numgame', 'queryid', 'auserid', 'teamid']
        );

        if ($dbman->index_exists($table, $index)) {
            $dbman->drop_index($table, $index);
        }

        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2024111904)) {
        $table = new xmldb_table('mmogame_aa_stats');
        $field = new xmldb_field('teamid');

        if ($dbman->field_exists($table, $field)) {
            $dbman->drop_field($table, $field);
        }

        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2024111915)) {
        $table = new xmldb_table('mmogame_aa_stats');
        $field = new xmldb_field('teamid', XMLDB_TYPE_INTEGER, 10, null, null, null, '0');
        if ($dbman->field_exists($table, $field)) {
            $dbman->rename_field($table, $field, 'numteam');
        }
        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2024111916)) {
        $table = new xmldb_table('mmogame_aa_stats');
        $field = new xmldb_field('numteam', XMLDB_TYPE_INTEGER, 10, null, null, null, '0');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        $index = new xmldb_index(
            'index_unique',
            XMLDB_INDEX_UNIQUE,
            ['mmogameid', 'numgame', 'queryid', 'auserid', 'numteam']
        );

        if (!$dbman->index_exists($table, $index)) {
            $dbman->add_index($table, $index);
        }
        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2025021500)) {
        $table = new xmldb_table('mmogame_aa_grades');
        $field = new xmldb_field('score');

        if ($dbman->field_exists($table, $field)) {
            $dbman->drop_field($table, $field);
        }
        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2025021501)) {
        $table = new xmldb_table('mmogame_aa_grades');
        $field = new xmldb_field('sumscore2');

        if ($dbman->field_exists($table, $field)) {
            $dbman->drop_field($table, $field);
        }
        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2025021509)) {
        // Define field percent to be added to mmogame_am_aduel_pairs.
        $table = new xmldb_table('mmogame_am_aduel_pairs');
        $field = new xmldb_field('percent', XMLDB_TYPE_FLOAT, null, null, XMLDB_NOTNULL, null, '0');

        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2025021510)) {
        $table = new xmldb_table('mmogame_aa_stats');
        $field = new xmldb_field('islastcorrect', XMLDB_TYPE_INTEGER, 1, null, null, null, '0');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2025021511)) {
        $table = new xmldb_table('mmogame_aa_stats');
        $field = new xmldb_field('position');

        if ($dbman->field_exists($table, $field)) {
            $dbman->drop_field($table, $field);
        }

        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2025021512)) {
        $table = new xmldb_table('mmogame_aa_stats');
        $field = new xmldb_field('count1');

        if ($dbman->field_exists($table, $field)) {
            $dbman->drop_field($table, $field);
        }

        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2025021513)) {
        $table = new xmldb_table('mmogame_aa_stats');
        $field = new xmldb_field('count2');

        if ($dbman->field_exists($table, $field)) {
            $dbman->drop_field($table, $field);
        }

        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2025021514)) {
        $table = new xmldb_table('mmogame_aa_stats');
        $field = new xmldb_field('countanswers');

        if ($dbman->field_exists($table, $field)) {
            $dbman->drop_field($table, $field);
        }

        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2025021515)) {
        $table = new xmldb_table('mmogame_aa_stats');
        $field = new xmldb_field('countcompleted');

        if ($dbman->field_exists($table, $field)) {
            $dbman->drop_field($table, $field);
        }

        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2025021601)) {
        $table = new xmldb_table('mmogame_aa_grades');
        $field = new xmldb_field('countquestions', XMLDB_TYPE_INTEGER, 10, null, null, null, '0');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2025022400)) {
        $table = new xmldb_table('mmogame_aa_avatars');
        $field = new xmldb_field('ishidden');

        if ($dbman->field_exists($table, $field)) {
            $dbman->drop_field($table, $field);
        }

        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2025050600)) {
        $table = new xmldb_table('mmogame_am_aduel_pairs');
        $field = new xmldb_field('percent', XMLDB_TYPE_FLOAT, null, null, XMLDB_NOTNULL, null, '0');
        if ($dbman->field_exists($table, $field)) {
            $dbman->rename_field($table, $field, 'score');
        }
        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2025050601)) {
        // Define field theta to be added to mmogame_aa_grades.
        $table = new xmldb_table('mmogame_aa_grades');
        $field = new xmldb_field('theta', XMLDB_TYPE_FLOAT, null, null, XMLDB_NOTNULL, null, '0');

        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2025050700)) {
        $table = new xmldb_table('mmogame_aa_irt');

        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', XMLDB_UNSIGNED, XMLDB_NOTNULL, XMLDB_SEQUENCE);
        $table->add_field('mmogameid', XMLDB_TYPE_INTEGER, '10', XMLDB_UNSIGNED, XMLDB_NOTNULL, null, '0');
        $table->add_field('numgame', XMLDB_TYPE_INTEGER, '10', XMLDB_UNSIGNED, XMLDB_NOTNULL, null, '0');
        $table->add_field('queryid', XMLDB_TYPE_INTEGER, '10', XMLDB_UNSIGNED, XMLDB_NOTNULL, null, '0');
        $table->add_field('difficulty', XMLDB_TYPE_FLOAT, null, null, XMLDB_NOTNULL, null, '0');

        $table->add_key('PRIMARY', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('mmogameidnumgamequeryid', XMLDB_KEY_UNIQUE, ['mmogameid', 'numgame', 'queryid']);

        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }
        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2025050701)) {
        // Define field timemodified to be added to mmogame_aa_irt.
        $table = new xmldb_table('mmogame_aa_irt');
        $field = new xmldb_field('timemodified', XMLDB_TYPE_INTEGER, 10, true, XMLDB_NOTNULL, null, '0');

        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2025050702)) {
        // Define field countalone to be added to mmogame_aa_grades.
        $table = new xmldb_table('mmogame_aa_grades');
        $field = new xmldb_field('countalone', XMLDB_TYPE_INTEGER, 10, true, XMLDB_NOTNULL, null, '0');

        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2025050703)) {
        // Define field info to be added to mmogame_aa_states.
        $table = new xmldb_table('mmogame_aa_states');
        $field = new xmldb_field('info', XMLDB_TYPE_TEXT);

        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2025050704)) {
        // Define field nextquery to be added to mmogame_aa_grades.
        $table = new xmldb_table('mmogame_aa_stats');
        $field = new xmldb_field('nextquery', XMLDB_TYPE_INTEGER, 10, true, XMLDB_NOTNULL, null, '0');

        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2025050705)) {
        // Define field irtrank to be added to mmogame_aa_irt.
        $table = new xmldb_table('mmogame_aa_irt');
        $field = new xmldb_field('irtrank', XMLDB_TYPE_INTEGER, 10, true, XMLDB_NOTNULL, null, '0');

        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2025050706)) {
        // Define field irtrank to be added to mmogame_aa_grades.
        $table = new xmldb_table('mmogame_aa_grades');
        $field = new xmldb_field('irtrank', XMLDB_TYPE_INTEGER, 10, true, XMLDB_NOTNULL, null, '0');

        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2025052502)) {
        // Used when computed from scratch theta.
        $table = new xmldb_table('mmogame_aa_grades');
        $field = new xmldb_field('thetafull', XMLDB_TYPE_FLOAT, null, null, XMLDB_NOTNULL, null, '0');

        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2025052503)) {
        // Define field difficultyfull to be added to mmogame_aa_irt.
        $table = new xmldb_table('mmogame_aa_irt');
        $field = new xmldb_field('difficultyfull', XMLDB_TYPE_FLOAT, null, null, XMLDB_NOTNULL, null, '0');

        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2025082808)) {
        // Define field enabled to be added to mmogame.
        $table = new xmldb_table('mmogame_aa_users');
        $field = new xmldb_field('splitnum', XMLDB_TYPE_INTEGER, '4');

        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2025102601)) {
        // Define field enabled to be added to mmogame.
        $table = new xmldb_table('mmogame');
        $field = new xmldb_field('modelparams', XMLDB_TYPE_TEXT, null, null, null, null, null, 'qbankparams');

        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2025102907)) {
        // Define field type to be added to mmogame.
        $table = new xmldb_table('mmogame_aa_users');
        $field = new xmldb_field('lastip', XMLDB_TYPE_CHAR, '50');

        if ($dbman->field_exists($table, $field)) {
            $dbman->change_field_type($table, $field);
        }
        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2025102909)) {
        // Define field numgame to be added to mmogame.
        $table = new xmldb_table('mmogame');
        $field = new xmldb_field('subcategories', XMLDB_TYPE_INTEGER, '1', null, null, null, 0, 'qbankparams');

        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2026010800)) {
        $table = new xmldb_table('mmogame');
        $field = new xmldb_field('model', XMLDB_TYPE_CHAR, 30, null, true, null);
        if ($dbman->field_exists($table, $field)) {
            $dbman->rename_field($table, $field, 'mode');
        }
        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2026010801)) {
        $table = new xmldb_table('mmogame');
        $field = new xmldb_field('modelparams', XMLDB_TYPE_TEXT);
        if ($dbman->field_exists($table, $field)) {
            $dbman->rename_field($table, $field, 'modeparams');
        }
        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2026011600)) {
        $table = new xmldb_table('mmogame_aa_irt_key');

        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', XMLDB_UNSIGNED, XMLDB_NOTNULL, XMLDB_SEQUENCE);
        $table->add_field('mmogameid', XMLDB_TYPE_INTEGER, '10', XMLDB_UNSIGNED, XMLDB_NOTNULL, null, '0');
        $table->add_field('numgame', XMLDB_TYPE_INTEGER, '10', XMLDB_UNSIGNED, XMLDB_NOTNULL, null, '0');
        $table->add_field('userid', XMLDB_TYPE_INTEGER, '10', XMLDB_UNSIGNED, XMLDB_NOTNULL, null, '0');
        $table->add_field('timecomputed', XMLDB_TYPE_INTEGER, 10, null, XMLDB_NOTNULL, null, '0');
        $table->add_field("filter", XMLDB_TYPE_TEXT);
        $table->add_key('PRIMARY', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_index('index_unique', XMLDB_INDEX_UNIQUE, ['mmogameid', 'numgame', 'userid']);

        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }
        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2026011603)) {
        $table = new xmldb_table('mmogame_aa_irt_ausers');

        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', XMLDB_UNSIGNED, XMLDB_NOTNULL, XMLDB_SEQUENCE);
        $table->add_field('keyid', XMLDB_TYPE_INTEGER, '10', XMLDB_UNSIGNED, XMLDB_NOTNULL, null, '0');
        $table->add_field('position', XMLDB_TYPE_INTEGER, '10', XMLDB_UNSIGNED, XMLDB_NOTNULL, null, '0');
        $table->add_field('mmogameid', XMLDB_TYPE_INTEGER, '10', XMLDB_UNSIGNED, XMLDB_NOTNULL, null, '0');
        $table->add_field('numgame', XMLDB_TYPE_INTEGER, '10', XMLDB_UNSIGNED, XMLDB_NOTNULL, null, '0');
        $table->add_field('auserid', XMLDB_TYPE_INTEGER, '10', XMLDB_UNSIGNED, XMLDB_NOTNULL, null, '0');
        $table->add_field('theta', XMLDB_TYPE_FLOAT);
        $table->add_field('theta_online', XMLDB_TYPE_FLOAT);
        $table->add_field('corrects', XMLDB_TYPE_INTEGER, 10);
        $table->add_field('wrongs', XMLDB_TYPE_INTEGER, 10);
        $table->add_field('nulls', XMLDB_TYPE_INTEGER, 10);
        $table->add_field('queries', XMLDB_TYPE_INTEGER, 10);
        $table->add_field('percent', XMLDB_TYPE_FLOAT);

        $table->add_key('PRIMARY', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_index('keyid', XMLDB_INDEX_NOTUNIQUE, ['keyid']);

        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }
        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2026011604)) {
        $table = new xmldb_table('mmogame_aa_irt_queries');

        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', XMLDB_UNSIGNED, XMLDB_NOTNULL, XMLDB_SEQUENCE);
        $table->add_field('keyid', XMLDB_TYPE_INTEGER, '10', XMLDB_UNSIGNED, XMLDB_NOTNULL, null, '0');
        $table->add_field('position', XMLDB_TYPE_INTEGER, '10', XMLDB_UNSIGNED, XMLDB_NOTNULL, null, '0');
        $table->add_field('queryid', XMLDB_TYPE_INTEGER, 10);
        $table->add_field('name', XMLDB_TYPE_CHAR, 40);
        $table->add_field('querytext', XMLDB_TYPE_TEXT);
        $table->add_field('b', XMLDB_TYPE_FLOAT);
        $table->add_field('b_online', XMLDB_TYPE_FLOAT);
        $table->add_field('seb', XMLDB_TYPE_FLOAT);
        $table->add_field('infit', XMLDB_TYPE_FLOAT);
        $table->add_field('std_infit', XMLDB_TYPE_FLOAT);
        $table->add_field('outfit', XMLDB_TYPE_FLOAT);
        $table->add_field('std_outfit', XMLDB_TYPE_FLOAT);
        $table->add_field('corrects', XMLDB_TYPE_INTEGER, 10);
        $table->add_field('wrongs', XMLDB_TYPE_INTEGER, 10);
        $table->add_field('nulls', XMLDB_TYPE_INTEGER, 10);
        $table->add_field('percent', XMLDB_TYPE_FLOAT, 10);

        $table->add_key('PRIMARY', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_index('keyid', XMLDB_INDEX_NOTUNIQUE, ['keyid']);

        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }
        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2026040300)) {
        $table = new xmldb_table('mmogame_aa_users_guid');
        $field = new xmldb_field('lastlogin', XMLDB_TYPE_INTEGER, 10, true, XMLDB_NOTNULL, null, '0');

        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2026042003)) {
        $table = new xmldb_table('mmogame');
        $index = new xmldb_index('fastjson', XMLDB_INDEX_UNIQUE, ['fastjson']);

        if ($dbman->index_exists($table, $index)) {
            $dbman->drop_index($table, $index);
        }

        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2026042004)) {
        $table = new xmldb_table('mmogame');
        $field = new xmldb_field('fastjson');

        if ($dbman->field_exists($table, $field)) {
            $dbman->drop_field($table, $field);
        }

        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2026042005)) {
        $table = new xmldb_table('mmogame');
        $field = new xmldb_field('timefastjson');

        if ($dbman->field_exists($table, $field)) {
            $dbman->drop_field($table, $field);
        }

        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2026043000)) {
        // Define field statetime to be added to mmogame.
        $table = new xmldb_table('mmogame_aa_states');
        $field = new xmldb_field('statetime', XMLDB_TYPE_FLOAT, null, null, XMLDB_NOTNULL, null, '0');

        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2026050403)) {
        $DB->delete_records_select(
            'mmogame_aa_avatars',
            'directory=? AND filename=?',
            ['cartoon', '1540767160.svg']
        );
        $sql = "UPDATE {mmogame_aa_avatars} SET filename=? WHERE directory=? AND filename=?";
        $DB->execute($sql, ['angel.svg', 'cartoon', 'angel01.svg']);

        $sql = "UPDATE {mmogame_aa_avatars} SET filename=? WHERE directory=? AND filename=?";
        $DB->execute($sql, ['dancer.svg', 'cartoon', 'dancer113.svg']);

        $sql = "UPDATE {mmogame_aa_avatars} SET directory=? WHERE directory=? AND filename=?";
        $DB->execute($sql, ['animals', 'cartoon', 'dinosaur.svg']);

        $sql = "UPDATE {mmogame_aa_avatars} SET directory=? WHERE directory=? AND filename=?";
        $DB->execute($sql, ['people', 'cartoon', 'doctor.svg']);

        $DB->delete_records_select(
            'mmogame_aa_avatars',
            'directory=? AND filename=?',
            ['cartoon', 'online-shopping.svg']
        );

        $sql = "UPDATE {mmogame_aa_avatars} SET filename=? WHERE directory=? AND filename=?";
        $DB->execute($sql, ['perplexed_female.svg', 'cartoon', 'publicdomainq.svg']);

        $DB->delete_records_select(
            'mmogame_aa_avatars',
            'directory=? AND filename=?',
            ['cartoon', 'ruby-martin74.svg']
        );

        $DB->delete_records_select(
            'mmogame_aa_avatars',
            'directory=? AND filename=?',
            ['people', 'chef.svg']
        );

        $DB->delete_records_select(
            'mmogame_aa_avatars',
            'directory=? AND filename=?',
            ['people', 'fisherman.svg']
        );

        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2026050901)) {
        // Maybe percent or theta (IRT).
        $table = new xmldb_table('mmogame_am_aduel_pairs');
        $field = new xmldb_field('percent', XMLDB_TYPE_FLOAT);
        if ($dbman->field_exists($table, $field)) {
            $dbman->rename_field($table, $field, 'score');
        }
        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2026051000)) {
        $table = new xmldb_table('mmogame_aa_irt_log');

        if ($dbman->table_exists($table)) {
            $dbman->drop_table($table);
        }
        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2026051407)) {
        // Define field type to be added to mmogame.
        $table = new xmldb_table('mmogame_aa_users');
        $field = new xmldb_field('sessionkey', XMLDB_TYPE_CHAR, '64', null, XMLDB_NOTNULL);

        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2026051408)) {
        $table = new xmldb_table('mmogame_aa_users');
        $field = new xmldb_field('sessionexpires', XMLDB_TYPE_INTEGER, 10, true, XMLDB_NOTNULL, null, '0');

        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);

            $recs = $DB->get_records_select('mmogame_aa_users', 'sessionkey=?', ['']);
            foreach ($recs as $rec) {
                $upd = new stdClass();
                $upd->id = $rec->id;
                $upd->sessionkey = bin2hex(random_bytes(32));
                $upd->sessionexpires = time() + 86400;
                $DB->update_record('mmogame_aa_users', $upd);
            }
        }
        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2026051500)) {
        // Define field mmogameid to be added to mmogame_aa_users.
        $table = new xmldb_table('mmogame_aa_users');
        $field = new xmldb_field('mmogameid', XMLDB_TYPE_INTEGER, '10', XMLDB_UNSIGNED, XMLDB_NOTNULL, null, '0', 'id');

        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2026051501)) {
        $table = new xmldb_table('mmogame_aa_users');
        $index = new xmldb_index('usercontext', XMLDB_INDEX_UNIQUE, ['mmogameid', 'kind', 'instanceid', 'splitnum']);

        if (!$DB->get_manager()->index_exists($table, $index)) {
            $DB->get_manager()->add_index($table, $index);
        }

        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2026051502)) {
        $table = new xmldb_table('mmogame_aa_users');
        $index = new xmldb_index('sessionkey', XMLDB_INDEX_UNIQUE, ['sessionkey']);

        if (!$DB->get_manager()->index_exists($table, $index)) {
            $DB->get_manager()->add_index($table, $index);
        }

        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2026051813)) {
        $table = new xmldb_table('mmogame_aa_grades');
        $field = new xmldb_field('sumscore', XMLDB_TYPE_FLOAT);
        if ($dbman->field_exists($table, $field)) {
            $dbman->rename_field($table, $field, 'grade');
        }
        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2026051814)) {
        $table = new xmldb_table('mmogame_aa_grades');
        $field = new xmldb_field('countscore', XMLDB_TYPE_INTEGER);
        if ($dbman->field_exists($table, $field)) {
            $dbman->drop_field($table, $field);
        }
        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2026051816)) {
        $table = new xmldb_table('mmogame_am_aduel_pairs');
        $field = new xmldb_field('score', XMLDB_TYPE_FLOAT);

        if ($dbman->field_exists($table, $field)) {
            $dbman->drop_field($table, $field);
        }

        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2026051817)) {
        $table = new xmldb_table('mmogame_am_aduel_pairs');
        $field = new xmldb_field('tool1numattempt1', XMLDB_TYPE_INTEGER);

        if ($dbman->field_exists($table, $field)) {
            $dbman->drop_field($table, $field);
        }

        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2026051818)) {
        $table = new xmldb_table('mmogame_am_aduel_pairs');
        $field = new xmldb_field('tool1numattempt2', XMLDB_TYPE_INTEGER);

        if ($dbman->field_exists($table, $field)) {
            $dbman->drop_field($table, $field);
        }

        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2026051819)) {
        $table = new xmldb_table('mmogame_am_aduel_pairs');
        $field = new xmldb_field('tool2numattempt1', XMLDB_TYPE_INTEGER);

        if ($dbman->field_exists($table, $field)) {
            $dbman->drop_field($table, $field);
        }

        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2026051820)) {
        $table = new xmldb_table('mmogame_am_aduel_pairs');
        $field = new xmldb_field('tool2numattempt2', XMLDB_TYPE_INTEGER);

        if ($dbman->field_exists($table, $field)) {
            $dbman->drop_field($table, $field);
        }

        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2026051821)) {
        $table = new xmldb_table('mmogame_am_aduel_pairs');
        $field = new xmldb_field('tool2numattempt2', XMLDB_TYPE_INTEGER);

        if ($dbman->field_exists($table, $field)) {
            $dbman->drop_field($table, $field);
        }

        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2026051822)) {
        $table = new xmldb_table('mmogame_am_aduel_pairs');
        $field = new xmldb_field('tool3numattempt1', XMLDB_TYPE_INTEGER);

        if ($dbman->field_exists($table, $field)) {
            $dbman->drop_field($table, $field);
        }

        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2026051823)) {
        $table = new xmldb_table('mmogame_am_aduel_pairs');
        $field = new xmldb_field('tool3numattempt2', XMLDB_TYPE_INTEGER);

        if ($dbman->field_exists($table, $field)) {
            $dbman->drop_field($table, $field);
        }

        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2026051825)) {
        $table = new xmldb_table('mmogame_aa_grades');
        $field = new xmldb_field('irtrank', XMLDB_TYPE_INTEGER);
        if ($dbman->field_exists($table, $field)) {
            $dbman->drop_field($table, $field);
        }
        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2026051828)) {
        $table = new xmldb_table('mmogame_aa_states');
        $field = new xmldb_field('hashcompute', XMLDB_TYPE_CHAR, '32', null, XMLDB_NOTNULL);

        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2026051829)) {
        $oldtable = new xmldb_table('mmogame_aa_irt');
        $newtable = new xmldb_table('mmogame_as_irt');

        if ($dbman->table_exists($oldtable) && !$dbman->table_exists($newtable)) {
            $dbman->rename_table($oldtable, 'mmogame_as_irt');
        }
        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2026051830)) {
        $oldtable = new xmldb_table('mmogame_aa_irt_queries');
        $newtable = new xmldb_table('mmogame_as_irt_queries');

        if ($dbman->table_exists($oldtable) && !$dbman->table_exists($newtable)) {
            $dbman->rename_table($oldtable, 'mmogame_as_irt_queries');
        }
        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2026051831)) {
        $oldtable = new xmldb_table('mmogame_aa_irt_key');
        $newtable = new xmldb_table('mmogame_as_irt_key');

        if ($dbman->table_exists($oldtable) && !$dbman->table_exists($newtable)) {
            $dbman->rename_table($oldtable, 'mmogame_as_irt_key');
        }
        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2026051835)) {
        $table = new xmldb_table('mmogame_aa_stats');
        $field = new xmldb_field('randkey', XMLDB_TYPE_INTEGER, 10);
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2026051901)) {
        $table = new xmldb_table('mmogame_aa_states');
        $field = new xmldb_field('countqueries', XMLDB_TYPE_INTEGER, 10);
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2026051902)) {
        $table = new xmldb_table('mmogame_aa_stats');
        $field = new xmldb_field('percent');

        if ($dbman->field_exists($table, $field)) {
            $dbman->drop_field($table, $field);
        }

        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2026051903)) {
        $table = new xmldb_table('mmogame_aa_users');
        $field = new xmldb_field('hashcompute', XMLDB_TYPE_CHAR, '32', null, XMLDB_NOTNULL);

        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2026051904)) {
        $table = new xmldb_table('mmogame_aa_grades');
        $field = new xmldb_field('countquestions');

        if ($dbman->field_exists($table, $field)) {
            $dbman->drop_field($table, $field);
        }

        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2026051905)) {
        $table = new xmldb_table('mmogame_aa_grades');
        $field = new xmldb_field('countmastered', XMLDB_TYPE_INTEGER, '10', XMLDB_UNSIGNED, XMLDB_NOTNULL, null, '0', 'numteam');

        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2026051909)) {
        $table = new xmldb_table('mmogame_aa_stats');
        $field = new xmldb_field('nextquery', XMLDB_TYPE_INTEGER, 10, null, null, null, '0');
        if ($dbman->field_exists($table, $field)) {
            $dbman->rename_field($table, $field, 'nextattempt');
        }
        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2026052000)) {
        $table = new xmldb_table('mmogame_aa_stats');
        $field = new xmldb_field('islastcorrect');

        if ($dbman->field_exists($table, $field)) {
            $dbman->drop_field($table, $field);
        }

        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2026052100)) {
        $table = new xmldb_table('mmogame_am_aduel_pairs');
        $field = new xmldb_field('tools1', XMLDB_TYPE_INTEGER, '2');

        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2026052102)) {
        $table = new xmldb_table('mmogame_am_aduel_pairs');
        $field = new xmldb_field('tools2', XMLDB_TYPE_INTEGER, '2');

        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2026052200)) {
        $table = new xmldb_table('mmogame');
        $field = new xmldb_field('selection', XMLDB_TYPE_CHAR, 20, null, null, null, '', 'modeparams');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2026052300)) {
        // Define field rankvalue1 to be added to mmogame_am_aduel_pairs.
        $table = new xmldb_table('mmogame_am_aduel_pairs');
        $field = new xmldb_field('rankvalue1', XMLDB_TYPE_FLOAT);

        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2026052301)) {
        // Define field isvalid to be added to mmogame_aa_stats.
        $table = new xmldb_table('mmogame_aa_stats');
        $field = new xmldb_field('isvalid', XMLDB_TYPE_INTEGER, 1, null, null, null, '1');

        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2026052400)) {
        // Define field isvalid to be added to mmogame_aa_stats.
        $table = new xmldb_table('mmogame_as_irt');
        $field = new xmldb_field('isvalid', XMLDB_TYPE_INTEGER, 1, null, null, null, '1');

        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2026052401)) {
        // Define field serialcorrects to be added to mmogame_aa_stats.
        $table = new xmldb_table('mmogame_aa_stats');
        $field = new xmldb_field('serialcorrects', XMLDB_TYPE_INTEGER, 10, true, XMLDB_NOTNULL, null, '0');

        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2026052404)) {
        $table = new xmldb_table('mmogame_as_heuristic');

        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', XMLDB_UNSIGNED, XMLDB_NOTNULL, XMLDB_SEQUENCE);
        $table->add_field('mmogameid', XMLDB_TYPE_INTEGER, '10', XMLDB_UNSIGNED, XMLDB_NOTNULL, null, '0');
        $table->add_field('numgame', XMLDB_TYPE_INTEGER, '10', XMLDB_UNSIGNED, XMLDB_NOTNULL, null, '0');
        $table->add_field('queryid', XMLDB_TYPE_INTEGER, '10', XMLDB_UNSIGNED, XMLDB_NOTNULL, null, '0');
        $table->add_field('isvalid', XMLDB_TYPE_INTEGER, 1, null, null, null, '1');
        $table->add_field('countcorrect', XMLDB_TYPE_INTEGER, 10, null, XMLDB_NOTNULL, null, '0');
        $table->add_field('countused', XMLDB_TYPE_INTEGER, 10, null, XMLDB_NOTNULL, null, '0');
        $table->add_field('percent', XMLDB_TYPE_FLOAT);

        $table->add_key('PRIMARY', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('mmogameidnumgamequeryid', XMLDB_KEY_UNIQUE, ['mmogameid', 'numgame', 'queryid']);

        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }
        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2026052501)) {
        $table = new xmldb_table('mmogame');
        $field = new xmldb_field('numattempt');

        if ($dbman->field_exists($table, $field)) {
            $dbman->drop_field($table, $field);
        }

        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2026052202)) {
        $table = new xmldb_table('mmogame');
        $field = new xmldb_field('selectionsort', XMLDB_TYPE_CHAR, 20, null, null, null, '', 'selection');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2026052503)) {
        $table = new xmldb_table('mmogame_aa_states');
        $index = new xmldb_index('mmogameidnumgame', XMLDB_INDEX_UNIQUE, ['mmogameid', 'numgame']);

        if (!$DB->get_manager()->index_exists($table, $index)) {
            $DB->get_manager()->add_index($table, $index);
        }

        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2026052504)) {
        $table = new xmldb_table('mmogame_aa_stats');
        $index = new xmldb_index(
            'mmogamenumgameauseridnextattempt',
            XMLDB_INDEX_NOTUNIQUE,
            ['mmogameid', 'numgame', 'auserid', 'nextattempt']
        );

        if (!$DB->get_manager()->index_exists($table, $index)) {
            $DB->get_manager()->add_index($table, $index);
        }

        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2026052505)) {
        $table = new xmldb_table('mmogame_as_irt');
        $index = new xmldb_index('mmogamenumgamequeryid', XMLDB_INDEX_UNIQUE, ['mmogameid', 'numgame', 'queryid']);

        if (!$DB->get_manager()->index_exists($table, $index)) {
            $DB->get_manager()->add_index($table, $index);
        }

        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2026052506)) {
        $table = new xmldb_table('mmogame_aa_grades');
        $index = new xmldb_index('mmogamenumgamegrade', XMLDB_INDEX_UNIQUE, ['mmogameid', 'numgame', 'grade']);

        if (!$DB->get_manager()->index_exists($table, $index)) {
            $DB->get_manager()->add_index($table, $index);
        }

        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < ($ver = 2026052507)) {
        $table = new xmldb_table('mmogame_aa_grades');
        $index = new xmldb_index('mmogamenumgamecountmastered', XMLDB_INDEX_UNIQUE, ['mmogameid', 'numgame', 'countmastered']);

        if (!$DB->get_manager()->index_exists($table, $index)) {
            $DB->get_manager()->add_index($table, $index);
        }

        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    // Stage 2A: collaborative round persistence (no public modes enabled).
    if ($oldversion < ($ver = 2026120900)) {
        $table = new xmldb_table('mmogame_am_coll_rounds');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
        $table->add_field('mmogameid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null);
        $table->add_field('numgame', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null);
        $table->add_field('groupkey', XMLDB_TYPE_CHAR, '64', null, XMLDB_NOTNULL, null);
        $table->add_field('roundno', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null);
        $table->add_field('queryid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null);
        $table->add_field('roundstate', XMLDB_TYPE_TEXT, null, null, XMLDB_NOTNULL, null);
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null);
        $table->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null);
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_index('scope', XMLDB_INDEX_UNIQUE, ['mmogameid', 'numgame', 'groupkey', 'roundno']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        $table = new xmldb_table('mmogame_am_coll_members');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
        $table->add_field('roundid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null);
        $table->add_field('auserid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null);
        $table->add_field('slotnum', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null);
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_index('roundmember', XMLDB_INDEX_UNIQUE, ['roundid', 'auserid']);
        $table->add_index('roundslot', XMLDB_INDEX_UNIQUE, ['roundid', 'slotnum']);
        $table->add_index('auserid', XMLDB_INDEX_NOTUNIQUE, ['auserid']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        $table = new xmldb_table('mmogame_am_coll_events');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
        $table->add_field('roundid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null);
        $table->add_field('requestkey', XMLDB_TYPE_CHAR, '64', null, XMLDB_NOTNULL, null);
        $table->add_field('auserid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null);
        $table->add_field('action', XMLDB_TYPE_CHAR, '12', null, XMLDB_NOTNULL, null);
        $table->add_field('answerid', XMLDB_TYPE_INTEGER, '10', null, null, null);
        $table->add_field('baserevision', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null);
        $table->add_field('revision', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null);
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null);
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_index('request', XMLDB_INDEX_UNIQUE, ['roundid', 'requestkey']);
        $table->add_index('roundrevision', XMLDB_INDEX_NOTUNIQUE, ['roundid', 'revision']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        upgrade_mod_savepoint(true, $ver, 'mmogame');
    }

    if ($oldversion < 2026120901) {
        // Service registration only; no database schema change.
        upgrade_mod_savepoint(true, 2026120901, 'mmogame');
    }

    if ($oldversion < 2026120902) {
        // Register question/advance services; snapshot is stored in existing roundstate.
        upgrade_mod_savepoint(true, 2026120902, 'mmogame');
    }

    if ($oldversion < 2026120903) {
        // Register development station start service.
        upgrade_mod_savepoint(true, 2026120903, 'mmogame');
    }

    if ($oldversion < 2026121000) {
        // Configured experimental modes and additional return fields; no schema change.
        upgrade_mod_savepoint(true, 2026121000, 'mmogame');
    }
    if ($oldversion < 2026121001) {
        $table = new xmldb_table('mmogame_am_coll_profiles');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
        $table->add_field('mmogameid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null);
        $table->add_field('numgame', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null);
        $table->add_field('auserid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null);
        $table->add_field('nickname', XMLDB_TYPE_CHAR, '50', null, null, null);
        $table->add_field('avatar', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null);
        $table->add_field('palette', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null);
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_index('scope', XMLDB_INDEX_UNIQUE, ['mmogameid', 'numgame', 'auserid']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }
        upgrade_mod_savepoint(true, 2026121001, 'mmogame');
    }
    if ($oldversion < 2026121002) {
        $table = new xmldb_table('mmogame_am_arg_roster');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
        $table->add_field('mmogameid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null);
        $table->add_field('numgame', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null);
        $table->add_field('rosterstate', XMLDB_TYPE_TEXT, null, null, XMLDB_NOTNULL, null);
        $table->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null);
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_index('scope', XMLDB_INDEX_UNIQUE, ['mmogameid', 'numgame']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }
        upgrade_mod_savepoint(true, 2026121002, 'mmogame');
    }
    if ($oldversion < 2026121300) {
        // Preserve the historic person-results table if upgrading from its former name.
        $oldtable = new xmldb_table('mmogame_aa_irt_ausers');
        $table = new xmldb_table('mmogame_as_irt_ausers');
        if ($dbman->table_exists($oldtable) && !$dbman->table_exists($table)) {
            $dbman->rename_table($oldtable, 'mmogame_as_irt_ausers');
        }
        // A single analysis can contain multiple persons, so keyid must not be unique.
        $index = new xmldb_index('keyid', XMLDB_INDEX_UNIQUE, ['keyid']);
        if ($dbman->index_exists($table, $index)) {
            $dbman->drop_index($table, $index);
        }
        $index = new xmldb_index('keyid', XMLDB_INDEX_NOTUNIQUE, ['keyid']);
        if (!$dbman->index_exists($table, $index)) {
            $dbman->add_index($table, $index);
        }
        // Retain old results but do not display them until recomputed with activity-scoped filters.
        $DB->set_field('mmogame_as_irt_key', 'timecomputed', 0);
        upgrade_mod_savepoint(true, 2026121300, 'mmogame');
    }
    if ($oldversion < 2026121516) {
        $table = new xmldb_table('mmogame_as_irt_key');
        $field = new xmldb_field('removedpersons', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'filter');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        upgrade_mod_savepoint(true, 2026121516, 'mmogame');
    }
    if ($oldversion < 2026122604) {
        $table = new xmldb_table('mmogame');
        $field = new xmldb_field('specificfeedback', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '0', 'striptags');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        upgrade_mod_savepoint(true, 2026122604, 'mmogame');
    }
    if ($oldversion < 2026122605) {
        // Enable feedback by default for new activities, preserving stored preferences.
        $table = new xmldb_table('mmogame');
        $field = new xmldb_field('specificfeedback', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '1', 'striptags');
        $dbman->change_field_default($table, $field);
        upgrade_mod_savepoint(true, 2026122605, 'mmogame');
    }
    return true;
}
