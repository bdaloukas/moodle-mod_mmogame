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
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

namespace mod_mmogame\local\mode;

/**
 * Presentation-only strings for shared-screen collaborative games.
 *
 * @package mod_mmogame
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class mmogame_collaborative_strings {
    /**
     * Mapping of client interface labels to language string identifiers.
     */
    private const CLIENT = [
        'Additional question feedback' => 'arguegraphadditionalfeedback',
        'Try this question again.' => 'arguegraphadditionalretry',
        'Earlier incorrect answers: ' => 'arguegraphadditionalwronganswers',
        'Repeated presentations' => 'arguegraphadditionalrepeats',
        'Retry unfinished; earlier answer retained for scoring.' => 'arguegraphadditionalunfinished',
        'Extra scores use the last completed answer to each question.' => 'arguegraphadditionalscoring',
        'Additional questions' => 'arguegraphadditionalquestions',
        'Additional questions: ' => 'arguegraphadditionalprogress',
        'Additional questions are excluded from the initial/final comparison.' => 'arguegraphadditionalcomparison',
        'New question: discuss together, then submit independently.' => 'arguegraphadditionalprompt',
        'No more questions. Wait for the teacher.' => 'collabui_flexible_client_5',
        'Not comparable' => 'collabui_flexible_client_4',
        'Not answered' => 'collabui_flexible_client_3',
        'N/A (different denominators or unresolved items)' => 'collabui_flexible_client_2',
        'No initial answers' => 'collabui_flexible_client_1',
        'Initial scores use submitted answers. Final scores use only questions answered by both partners.' =>
            'collabui_flexible_client_0',
        'Full screen' => 'collabui_full_screen_d15f886d',
        'Exit full screen' => 'collabui_exit_full_screen_3d9afdaa',
        'Exit the other full-screen view first.' => 'collabui_exit_the_other_full_screen_view_first_3246418f',
        'Full screen could not be changed. Continue in the normal view.' =>
            'collabui_full_screen_could_not_be_changed_conti_70886402',
        'Full screen is unavailable in this browser.' => 'collabui_full_screen_is_unavailable_in_this_bro_c6a7d4ac',
        'Connected gamepad slots: ' => 'collabui_connected_gamepad_slots_2a6d92ed',
        'No gamepads detected.' => 'collabui_no_gamepads_detected_a03c5361',
        'Experimental GUID mode: PIN-protected browser identity, no Moodle login. Use test data only. ' .
            'Keep browser storage; clearing it loses access to this station. Scores are not sent to Moodle ' .
            'grades.' =>
            'collabui_experimental_guid_mode_pin_protected_b_83a2ae67',
        'Experimental mode: test accounts only. Local slots share one Moodle account. Scores are not ' .
            'sent to the Moodle gradebook.' =>
            'collabui_experimental_mode_test_accounts_only_l_a694b209',
        'Controls and privacy' => 'collabui_controls_and_privacy_1edc99b4',
        'Player 1: number row 1–9. Player 2: NumPad 1–9 (Num Lock on). Players 1–4: click their own ' .
            'panel or use gamepads with browser indices 0–3 (first four face buttons). Gamepad buttons ' .
            'select options 1–4 only; release all face buttons before another answer. For more choices use ' .
            'the panel. Keep the game tab active. A single shared display hides submitted choices, not ' .
            'physical hand movements.' =>
            'collabui_player_1_number_row_1_9_player_2_numpa_178dfc31',
        'Left player: number row 1–9 or gamepad slot 1. Right player: NumPad 1–9 (Num Lock on) or ' .
            'gamepad slot 2. Gamepad face buttons select options 1–4 only. Release all face buttons before ' .
            'another answer. For more choices use the panel. Keep the game tab active. A single shared ' .
            'display hides submitted choices, not physical hand movements.' =>
            'collabui_left_player_number_row_1_9_or_gamepad__9b6a7a91',
        'Decision rule' => 'collabui_decision_rule_7cbb0f5b',
        'Number of players' => 'collabui_number_of_players_71b76939',
        'Majority' => 'collabui_majority_151b1d56',
        'Unanimity' => 'collabui_unanimity_18b552ce',
        ' players' => 'collabui_players_6d17227f',
        ' players / round ' => 'collabui_players_round_4af3fc48',
        'Start / resume' => 'collabui_start_resume_b6b3921e',
        'Refresh round' => 'collabui_refresh_round_930f22c9',
        'Next question' => 'collabui_next_question_2cc42c6e',
        'Loading…' => 'collabui_loading_33ce4174',
        'Select group size and start.' => 'collabui_select_group_size_and_start_8196dfc4',
        'Select rule and group size.' => 'collabui_select_rule_and_group_size_c2f54798',
        'Submit initial answers independently.' => 'collabui_submit_initial_answers_independently_6135385c',
        'Discuss and revise your answers.' => 'collabui_discuss_and_revise_your_answers_7b61106b',
        'Collective answer accepted.' => 'collabui_collective_answer_accepted_69469896',
        'Round ended without agreement.' => 'collabui_round_ended_without_agreement_b67ebf15',
        'Submitting…' => 'collabui_submitting_25bdf986',
        'Submitted' => 'collabui_submitted_2e00359b',
        'Waiting' => 'collabui_waiting_33d30632',
        ' [selected]' => 'collabui_selected_124a2a9e',
        ' [correct]' => 'collabui_correct_a76262b2',
        'Initial: ' => 'collabui_initial_c90e1729',
        ' / Final: ' => 'collabui_final_2d437efb',
        'Total initial: ' => 'collabui_total_initial_6501df43',
        ' — Total final: ' => 'collabui_total_final_31143f45',
        'Collective answer: ' => 'collabui_collective_answer_ad6686da',
        ' — Group score: ' => 'collabui_group_score_c7f26fdd',
        ' — Total group: ' => 'collabui_total_group_989d7850',
        ' — Unresolved: ' => 'collabui_unresolved_e5774c74',
        'Request failed or its outcome is uncertain. Refresh before continuing.' =>
            'collabui_request_failed_or_its_outcome_is_uncer_b44f738d',
        'The round changed. Check the current choices and submit again if needed.' =>
            'collabui_the_round_changed_check_the_current_ch_a8623b9f',
        'All eligible questions completed.' => 'collabui_all_eligible_questions_completed_a1138f85',
        'Unable to load player appearance settings.' => 'collabui_unable_to_load_player_appearance_setti_c333f427',
        'GUID mode requires browser local storage. Enable it and reload.' =>
            'collabui_guid_mode_requires_browser_local_stora_55d6884c',
        'Browser storage or configuration unavailable.' => 'collabui_browser_storage_or_configuration_unava_0e96886e',
        'Request failed. Refresh to check the latest state.' => 'collabui_request_failed_refresh_to_check_the_la_2517e272',
        'Left player' => 'collabui_left_player_0dd125fe',
        'Right player' => 'collabui_right_player_6a326a55',
        'None' => 'collabui_none_6eef6648',
        'Final results' => 'collabui_final_results_2851a38c',
        'Pair closed after a player withdrew. Final results cover resolved items only.' =>
            'collabui_pair_closed_after_a_player_withdrew_fi_3dd2d347',
        'Session ended early by the teacher.' => 'collabui_session_ended_early_by_the_teacher_84f28bd3',
        'Both players can see these results on the shared display. Final scores are based on pair ' .
            'answers, not an independent post-test. Unresolved items are excluded from final denominators; ' .
            'change is unavailable when any item is unresolved. No Moodle grades are updated.' =>
            'collabui_both_players_can_see_these_results_on__cb27a3d3',
        'Initial score: ' => 'collabui_initial_score_ee914edb',
        'Final score: ' => 'collabui_final_score_d230668d',
        'N/A (no resolved items)' => 'collabui_n_a_no_resolved_items_f795c07f',
        'Change: ' => 'collabui_change_d85dbc6b',
        'N/A (unresolved items)' => 'collabui_n_a_unresolved_items_fedaf93b',
        'Unresolved: ' => 'collabui_unresolved_5e3526e1',
        'Pair score: ' => 'collabui_pair_score_fd3abb68',
        ' (correct)' => 'collabui_correct_b9afa509',
        ' (incorrect)' => 'collabui_incorrect_bd7b0587',
        'Left initial: ' => 'collabui_left_initial_9a7b3aa1',
        'Right initial: ' => 'collabui_right_initial_18485f0e',
        'Pair final: ' => 'collabui_pair_final_68aa18c1',
        'Unresolved — no final answer' => 'collabui_unresolved_no_final_answer_e93fbadf',
        'Unresolved at session termination.' => 'collabui_unresolved_at_session_termination_a8d0ef11',
        'Not reached before session termination.' => 'collabui_not_reached_before_session_termination_d396398c',
        'Unresolved after a player withdrew.' => 'collabui_unresolved_after_a_player_withdrew_4cc71752',
        'Not reached before a player withdrew.' => 'collabui_not_reached_before_a_player_withdrew_b679b5f6',
        'Correct answer: ' => 'collabui_correct_answer_f7fa2080',
        'Initially agreed — no discussion required.' => 'collabui_initially_agreed_no_discussion_require_6130a4a8',
        'Discussion attempts: ' => 'collabui_discussion_attempts_ec10c668',
        'Pair closed after a player withdrew. Wait for teacher instructions.' =>
            'collabui_pair_closed_after_a_player_withdrew_wa_9ddc8b18',
        'Agreements reached: ' => 'collabui_agreements_reached_9900b0f8',
        ' — Initially agreed (skipped): ' => 'collabui_initially_agreed_skipped_63b90f71',
        'Disagreements processed (agreed or unresolved)' => 'collabui_disagreements_processed_agreed_or_unre_bee5449c',
        'Closed without agreement: ' => 'collabui_closed_without_agreement_cb3408eb',
        'Last agreement: ' => 'collabui_last_agreement_cc7c2495',
        ' (discussion attempts: ' => 'collabui_discussion_attempts_d095f1f3',
        'Session ended early by the teacher. Wait for teacher instructions.' =>
            'collabui_session_ended_early_by_the_teacher_wai_fa09bbe9',
        'All pairs closed. Wait for teacher instructions.' => 'collabui_all_pairs_closed_wait_for_teacher_inst_87d5f110',
        'All pairs complete. Wait for teacher instructions.' => 'collabui_all_pairs_complete_wait_for_teacher_in_5efc4cc4',
        'Your pair is closed. Wait for the others.' => 'collabui_your_pair_is_closed_wait_for_the_other_b6a65a47',
        'Your pair is complete. Wait for the others.' => 'collabui_your_pair_is_complete_wait_for_the_oth_d7d37dac',
        'View final results' => 'collabui_view_final_results_ac8806d1',
        'Discuss your different initial choices, then submit independently.' =>
            'collabui_discuss_your_different_initial_choices_635a9114',
        'No agreement yet. Discuss the last choices and submit again.' =>
            'collabui_no_agreement_yet_discuss_the_last_choi_ee7e88c3',
        'Discussion attempt: ' => 'collabui_discussion_attempt_153b7ee2',
        'Initial choice: ' => 'collabui_initial_choice_a6041ab3',
        'Previous discussion choice: ' => 'collabui_previous_discussion_choice_bf43418b',
        'Submitted — waiting for partner' => 'collabui_submitted_waiting_for_partner_72e3bbed',
        'Choose your answer' => 'collabui_choose_your_answer_33622389',
        'Refresh' => 'collabui_refresh_56e3badc',
        'Waiting for teacher configuration.' => 'collabui_waiting_for_teacher_configuration_0f8cf8b1',
        'Register this browser as one station (two players).' => 'collabui_register_this_browser_as_one_station_t_f57fb886',
        'Registration closed or full.' => 'collabui_registration_closed_or_full_873c2d52',
        'Join station' => 'collabui_join_station_eb9407a5',
        'Recover an existing station' => 'collabui_recover_an_existing_station_3eda5ad8',
        'Ask your teacher for a one-use recovery code. Use a persistent browser profile.' =>
            'collabui_ask_your_teacher_for_a_one_use_recover_93738c7d',
        'Recovery code' => 'collabui_recovery_code_3cb5fd8e',
        'Recover station' => 'collabui_recover_station_3b9c6fb8',
        'Enter the 32-character recovery code.' => 'collabui_enter_the_32_character_recovery_code_4837fbd2',
        'Station ' => 'collabui_station_aadc56cf',
        'Session cancelled before collaboration. Submitted initial answers are preserved. No final results are available.' =>
            'collabui_session_cancelled_before_collaboration_cc38d759',
        'Assigned seating' => 'collabui_assigned_seating_a297f797',
        'Left player stays. Right player destination: station ' => 'collabui_left_player_stays_right_player_destina_2b9dac15',
        'Right player destination' => 'collabui_right_player_destination_8f911935',
        'Original right player stays.' => 'collabui_original_right_player_stays_2570a2f2',
        'Right player: move to the destination above.' => 'collabui_right_player_move_to_the_destination_a_6e88e574',
        'Original right player: ' => 'collabui_original_right_player_12a68bb9',
        'Incoming right player' => 'collabui_incoming_right_player_02d4a491',
        'Expected right player: from station ' => 'collabui_expected_right_player_from_station_21190dfe',
        'Confirm only after both assigned players are seated. The teacher must verify seating in person.' =>
            'collabui_confirm_only_after_both_assigned_playe_3c7c017d',
        'Seating confirmed. Waiting for teacher approval.' => 'collabui_seating_confirmed_waiting_for_teacher__24dd3b59',
        'Seating not confirmed.' => 'collabui_seating_not_confirmed_8c479780',
        'Withdraw seating confirmation' => 'collabui_withdraw_seating_confirmation_bd1bd836',
        'Confirm assigned pair' => 'collabui_confirm_assigned_pair_02fa42be',
        'Teacher verified seating. These are your current player profiles.' =>
            'collabui_teacher_verified_seating_these_are_you_40f99563',
        'Wait for the teacher to start collaborative answers.' => 'collabui_wait_for_the_teacher_to_start_collabor_e03721df',
        'Nickname (not real name)' => 'collabui_nickname_not_real_name_da2f4719',
        'Avatar' => 'collabui_avatar_7631b26e',
        'Colour palette' => 'collabui_colour_palette_2cbbfe27',
        'Waiting for teacher to start.' => 'collabui_waiting_for_teacher_to_start_a89a01f4',
        ' answered' => 'collabui_answered_7635e915',
        'Left player answers completed' => 'collabui_left_player_answers_completed_415e8cf4',
        'Right player answers completed' => 'collabui_right_player_answers_completed_7f3736db',
        'Individual answers complete. Wait for the others.' => 'collabui_individual_answers_complete_wait_for_t_cd41a86e',
        'Save profiles' => 'collabui_save_profiles_6b14a010',
        'Another tab changed profiles. Saved versions reloaded.' => 'collabui_another_tab_changed_profiles_saved_ver_4f95728c',
        'Profiles saved.' => 'collabui_profiles_saved_5e237a58',
        'Save before refreshing or starting. Profiles lock when the teacher starts.' =>
            'collabui_save_before_refreshing_or_starting_pro_6b467b1b',
        'Loading collaborative test interface…' => 'collabui_loading_collaborative_test_interface_2bf42339',
        'Loading ArgueGraph…' => 'collabui_loading_arguegraph_591ca9a0',
        'Majority / Unanimity – development test' => 'collabui_majority_unanimity_development_test_1ce58044',
    ];
    /**
     * Mapping of teacher interface labels to language string identifiers.
     */
    private const TEACHER = [
        'Additional questions CSV' => 'arguegraphadditionalcsv',
        'Close current question — station ' => 'arguegraphclosequestion',
        ' Confirm ending collaboration now. All unanswered assigned questions remain unresolved; ' .
            'existing agreements are preserved.' => 'arguegraphconfirmend',
        'End collaboration and show results' => 'arguegraphendresults',
        'Initial scores use all submitted answers; final scores and transitions use only questions ' .
            'answered by both partners. Change is unavailable if the denominators differ or answers remain ' .
            'unresolved.' =>
            'collabui_flexible_teacher_4',
        'At least one left and one right player must submit an answer before matching.' => 'collabui_flexible_teacher_3',
        'End phase one and calculate new pairs' => 'collabui_flexible_teacher_2',
        'End individual answers whenever ready. Matching first maximises disagreements on shared ' .
            'answers, then the difference in correct-answer counts.' =>
            'collabui_flexible_teacher_1',
        ' | Total correct-answer count difference: ' => 'collabui_flexible_teacher_5',
        'Question mode (0 = teacher ends phase one; positive = legacy fixed count)' => 'collabui_flexible_teacher_0',
        'Delete saved session' => 'collabui_delete_0',
        'This permanently deletes the selected session responses, question snapshot and profiles. ' .
            'Export the results first. Station identities, Moodle logs and existing backups are not deleted.' =>
            'collabui_delete_1',
        'I confirm permanent deletion of session' => 'collabui_delete_2',
        'Saved session deleted.' => 'collabui_delete_3',
        'Read-only report from the saved session.' => 'collabui_results_5',
        'Session results unavailable.' => 'collabui_results_4',
        'Back to session history' => 'collabui_results_3',
        'Session results' => 'collabui_results_2',
        'Results' => 'collabui_results_1',
        'View results' => 'collabui_results_0',
        'Start a new session' => 'collabui_restart_0',
        'Previous results remain available in Session history. Stations must reload and enrol again. The PIN stays the same.' =>
            'collabui_restart_1',
        ' Confirm starting a new session.' => 'collabui_restart_2',
        'Questions' => 'collabui_history_20',
        'Phase' => 'collabui_history_19',
        'Position relative to current' => 'collabui_history_18',
        'Saved sessions: ' => 'collabui_history_17',
        'Next page' => 'collabui_history_16',
        'Previous page' => 'collabui_history_15',
        'Session history unavailable.' => 'collabui_history_14',
        'Back to teacher control' => 'collabui_history_13',
        'Teacher stopped' => 'collabui_history_12',
        'Initial answers / expected' => 'collabui_history_11',
        'Enrolled / expected stations' => 'collabui_history_10',
        'Last modified' => 'collabui_history_9',
        'Higher than current' => 'collabui_history_8',
        'Previous' => 'collabui_history_7',
        'Current' => 'collabui_history_6',
        'Session number' => 'collabui_history_5',
        'Only saved session summaries are shown. Last modified is not the start or end time. No session ' .
            'is reopened or changed here.' =>
            'collabui_history_4',
        'No saved sessions.' => 'collabui_history_3',
        'No roster has been saved for the current session.' => 'collabui_history_2',
        'Current session: ' => 'collabui_history_1',
        'Session history' => 'collabui_history_0',
        'Request not completed. Check the number of eligible questions, station count, phase and current revision.' =>
            'collabui_request_not_completed_check_the_number_c1f05b2c',
        'N/A (0 resolved)' => 'collabui_n_a_0_resolved_0f683842',
        'ArgueGraph — teacher control' => 'collabui_arguegraph_teacher_control_6e79ff22',
        'Experimental individual answers, supervised relocation and collaborative answers. Final scores ' .
            'and local pair feedback are available only after all pairs finish. Use test participants only.' =>
            'collabui_experimental_individual_answers_superv_9464e219',
        'Refresh progress' => 'collabui_refresh_progress_3f77e18f',
        'Number of stations (two players each)' => 'collabui_number_of_stations_two_players_each_a64ed6dd',
        'Number of questions' => 'collabui_number_of_questions_f6f94170',
        'Matching strategy' => 'collabui_matching_strategy_12fc1fd1',
        'Maximum disagreement, then minimum moves' => 'collabui_maximum_disagreement_then_minimum_move_9494ea12',
        'Maximum disagreement only' => 'collabui_maximum_disagreement_only_1fe05e12',
        'Configure phase one' => 'collabui_configure_phase_one_9f5ff2df',
        'Station entry link (use a separate browser profile or device identity for each station): ' =>
            'collabui_station_entry_link_use_a_separate_brow_547f433f',
        'Phase: ' => 'collabui_phase_fa06c136',
        ' | Stations: ' => 'collabui_stations_3a974844',
        ' | Answers: ' => 'collabui_answers_e6e9d68c',
        ' | Completed players: ' => 'collabui_completed_players_b9574d3c',
        'Strategy: ' => 'collabui_strategy_2af8c9b1',
        'Station' => 'collabui_station_4cb8d854',
        'Recover station access' => 'collabui_recover_station_access_0e078ca0',
        'Use only for an existing station that lost its browser identity. Verify the station number in ' .
            'person. The old browser loses access only when the replacement redeems the code. Codes expire ' .
            'in ten minutes; issuing another code for the same station invalidates the previous unused code.' =>
            'collabui_use_only_for_an_existing_station_that__f459666d',
        ' — one-use recovery code: ' => 'collabui_one_use_recovery_code_afb14adc',
        ' — keep private. Enter it on the replacement browser. Refreshing this page does not display the code again.' =>
            'collabui_keep_private_enter_it_on_the_replaceme_dae4e82a',
        'Station to recover' => 'collabui_station_to_recover_1e1391b7',
        'Choose station' => 'collabui_choose_station_4961025c',
        ' I verified this station and intend to replace its browser credential.' =>
            'collabui_i_verified_this_station_and_intend_to__126697a6',
        'Issue recovery code' => 'collabui_issue_recovery_code_c8842fca',
        'Cancel session before collaboration' => 'collabui_cancel_session_before_collaboration_c17603f2',
        'This ends the entire session. All submitted initial answers are preserved, but no further ' .
            'matching or collaborative score will be produced. Use when a pupil leaves or time runs out. ' .
            'This cannot be undone.' =>
            'collabui_this_ends_the_entire_session_all_submi_35c56594',
        'Reason' => 'collabui_reason_f219cc06',
        'Time limit' => 'collabui_time_limit_0d1fcc38',
        'Participant withdrawal' => 'collabui_participant_withdrawal_9ede231d',
        'Other interruption' => 'collabui_other_interruption_8ec16d11',
        'Choose reason' => 'collabui_choose_reason_7b3d2345',
        ' Confirm ending the entire session.' => 'collabui_confirm_ending_the_entire_session_6a2bb308',
        'Session cancelled before collaboration. Initial responses are preserved. No final scores are available.' =>
            'collabui_session_cancelled_before_collaboration_0b272d79',
        'Phase at cancellation: ' => 'collabui_phase_at_cancellation_d92d88e9',
        ' | Reason: ' => 'collabui_reason_7487ce2c',
        'Initial responses CSV' => 'collabui_initial_responses_csv_9b993193',
        'Start individual answers' => 'collabui_start_individual_answers_a61e39e8',
        'Calculate new pairs' => 'collabui_calculate_new_pairs_7f9ea200',
        'Total disagreement: ' => 'collabui_total_disagreement_e5c8b99a',
        ' | Right-player moves: ' => 'collabui_right_player_moves_e782f303',
        'Origin station (right player)' => 'collabui_origin_station_right_player_f4f25b53',
        'Destination station' => 'collabui_destination_station_8fe06d4a',
        'Seating acknowledgement' => 'collabui_seating_acknowledgement_14779662',
        'Confirmed' => 'collabui_confirmed_8cc7acb8',
        'Stations confirmed: ' => 'collabui_stations_confirmed_3132ef5d',
        'Check the actual seating in person, including stations whose right player stays. Each station ' .
            'must acknowledge its assigned pair.' =>
            'collabui_check_the_actual_seating_in_person_inc_df4aa6cd',
        'Verify seating and release new pairs' => 'collabui_verify_seating_and_release_new_pairs_1d635e53',
        'New pairs released. Current profiles follow the reassigned players.' =>
            'collabui_new_pairs_released_current_profiles_fo_26f35f19',
        'Start collaborative answers' => 'collabui_start_collaborative_answers_aae528f6',
        'Session ended early by the teacher. Remaining disagreements have no final answer.' =>
            'collabui_session_ended_early_by_the_teacher_rem_5f015b19',
        'Processed disagreements: ' => 'collabui_processed_disagreements_67a1c604',
        ' | Agreements: ' => 'collabui_agreements_89fccfa7',
        ' | Unresolved: ' => 'collabui_unresolved_91831e49',
        ' | Closed pairs: ' => 'collabui_closed_pairs_b50cbdc7',
        ' | Completed pairs: ' => 'collabui_completed_pairs_c2d00bd8',
        'Agreements reached' => 'collabui_agreements_reached_8a4af1fa',
        'Initially agreed (skipped)' => 'collabui_initially_agreed_skipped_650396fd',
        'Unresolved' => 'collabui_unresolved_eeccd83b',
        'Status' => 'collabui_status_bae7d5be',
        'Closed — left player withdrew' => 'collabui_closed_left_player_withdrew_ada63b36',
        'Closed — right player withdrew' => 'collabui_closed_right_player_withdrew_8efb58a4',
        'Closed early' => 'collabui_closed_early_3f498f67',
        'Complete' => 'collabui_complete_1f5a1abf',
        'Discussing' => 'collabui_discussing_bb3f4d92',
        'Only use this action when a pair cannot reach agreement. No final answer will be recorded. ' .
            'Completed ballots count; any pending vote is discarded. This cannot be undone. Refresh ' .
            'progress before each action.' =>
            'collabui_only_use_this_action_when_a_pair_canno_e16ea7a1',
        ' Confirm unresolved for station ' => 'collabui_confirm_unresolved_for_station_ac8c93b9',
        ' (bank entry ' => 'collabui_bank_entry_d7154837',
        ', discussion attempt ' => 'collabui_discussion_attempt_18d1dfc8',
        'Close current disagreement — station ' => 'collabui_close_current_disagreement_station_f477cfa7',
        'Departing current player — station ' => 'collabui_departing_current_player_station_50f83d8d',
        'Choose seat' => 'collabui_choose_seat_9c615c5e',
        ' Confirm player departure. Close this pair, preserve prior agreements, and leave remaining disagreements unresolved.' =>
            'collabui_confirm_player_departure_close_this_pa_81a44dd4',
        'Close pair due to withdrawal — station ' => 'collabui_close_pair_due_to_withdrawal_station_ef73a82a',
        ' Confirm ending the entire session. All remaining disagreements will be unresolved; existing agreements are preserved.' =>
            'collabui_confirm_ending_the_entire_session_all__5107b447',
        'End collaborative session early' => 'collabui_end_collaborative_session_early_ef78f665',
        'Final scores' => 'collabui_final_scores_206bf327',
        'Players CSV' => 'collabui_players_csv_8fcffb82',
        'Pairs CSV' => 'collabui_pairs_csv_290fc619',
        'Questions CSV' => 'collabui_questions_csv_379f2e03',
        'Responses CSV' => 'collabui_responses_csv_335ec4cf',
        'CSV exports use comma-separated UTF-8, origin-based player labels and frozen option positions. ' .
            'Treat them as pseudonymised research data.' =>
            'collabui_csv_exports_use_comma_separated_utf_8__f38e94d2',
        'Scores use the frozen question bank. Initially agreed questions retain their common answer. ' .
            'Final individual scores represent the pair response, not an independent post-test. Unresolved ' .
            'items are excluded from final score denominators and transitions; score change is unavailable ' .
            'if any item is unresolved. No Moodle grades are updated.' =>
            'collabui_scores_use_the_frozen_question_bank_in_7e287ef1',
        'Initial individual total: ' => 'collabui_initial_individual_total_983ccb37',
        ' | Final individual total: ' => 'collabui_final_individual_total_71b52a5b',
        ' | Group total: ' => 'collabui_group_total_c4398250',
        ' | Unresolved pair-items: ' => 'collabui_unresolved_pair_items_e2eb5136',
        ' | Disagreements: ' => 'collabui_disagreements_718821c6',
        ' | Discussion attempts: ' => 'collabui_discussion_attempts_5d68d53b',
        ' | Retries: ' => 'collabui_retries_b4337130',
        'Player (origin)' => 'collabui_player_origin_d4b0efa9',
        'Final station / seat' => 'collabui_final_station_seat_181f5381',
        'Initial' => 'collabui_initial_f145cc6f',
        'Final' => 'collabui_final_672b22cc',
        'Change' => 'collabui_change_64fbd995',
        'Wrong → correct' => 'collabui_wrong_correct_3ddfd4b2',
        'Correct → wrong' => 'collabui_correct_wrong_8d790e0d',
        'Correct → correct' => 'collabui_correct_correct_301618c8',
        'Wrong → wrong' => 'collabui_wrong_wrong_1cf26cfc',
        'Withdrew' => 'collabui_withdrew_92394df6',
        'N/A' => 'collabui_n_a_08d2e98e',
        'Yes' => 'collabui_yes_5397e058',
        'No' => 'collabui_no_816c52fd',
        'Left' => 'collabui_left_8ae1c34b',
        'Right' => 'collabui_right_954daa8b',
        'Initial individual total' => 'collabui_initial_individual_total_4c14f24a',
        'Final group score' => 'collabui_final_group_score_7d6200bc',
        'Disagreements' => 'collabui_disagreements_9a325f6b',
        'Skipped' => 'collabui_skipped_5a000ad7',
        'Attempts' => 'collabui_attempts_5a29585e',
        'Retries' => 'collabui_retries_13093e56',
        'Withdrawn seat' => 'collabui_withdrawn_seat_dcf5fd17',
        'Pair results' => 'collabui_pair_results_bb822afb',
        'Question' => 'collabui_question_002ff598',
        'Bank entry ID' => 'collabui_bank_entry_id_8a37bfb1',
        'Initial individual correct' => 'collabui_initial_individual_correct_f3e68a86',
        'Final individual correct' => 'collabui_final_individual_correct_6019f229',
        'Groups correct' => 'collabui_groups_correct_a5d6134c',
        'Unresolved (individual)' => 'collabui_unresolved_individual_af072ab5',
        'Question results' => 'collabui_question_results_fcba5cf8',
        'Final scoring could not be calculated from the completed snapshot. No records changed.' =>
            'collabui_final_scoring_could_not_be_calculated__b31e82b0',
        'Waiting for all stations or all individual responses. Refresh progress.' =>
            'collabui_waiting_for_all_stations_or_all_indivi_76138c23',
    ];
    /**
     * Mappings of enumerated values to language string identifiers.
     */
    private const ENUMS = [
        'phase_unconfigured' => 'unconfigured',
        'phase_unregistered' => 'unregistered',
        'phase_enrolling' => 'enrolling',
        'phase_initial' => 'initial',
        'phase_matched' => 'matched',
        'phase_relocated' => 'relocated',
        'phase_collaborative' => 'collaborative',
        'phase_collaborative_complete' => 'collaborative_complete',
        'phase_initial_cancelled' => 'initial_cancelled',
        'mode_majority' => 'majority',
        'mode_unanimity' => 'unanimity',
        'strategy_max_disagreement' => 'max_disagreement',
        'strategy_max_disagreement_min_moves' => 'max_disagreement_min_moves',
        'reason_time' => 'time',
        'reason_withdrawal' => 'withdrawal',
        'reason_other' => 'other',
    ];

    /**
     * Localized labels; preserve spaces used to separate adjacent values.
     *
     * @param string $english English source label.
     */
    public static function label(string $english): string {
        $key = self::CLIENT[$english] ?? self::TEACHER[$english] ?? null;
        if ($key === null) {
            return $english;
        }
        $left = substr($english, 0, strlen($english) - strlen(ltrim($english)));
        $right = substr($english, strlen(rtrim($english)));
        return $left . get_string($key, 'mod_mmogame') . $right;
    }

    /**
     * Translate a fixed enum for presentation only. Never use as a protocol value.
     *
     * @param string $type Type identifier.
     * @param string $value Input value to process.
     */
    public static function enum_label(string $type, string $value): string {
        $key = $type . '_' . $value;
        return isset(self::ENUMS[$key]) ? get_string('collabui_' . $key, 'mod_mmogame') : $value;
    }

    /**
     * Only client labels and the client-visible enum families are sent to stations.
     */
    public static function client(): array {
        $messages = [];
        foreach (self::CLIENT as $english => $key) {
            $messages[$english] = self::label($english);
        }
        $enums = [];
        foreach (self::ENUMS as $key => $value) {
            if (str_starts_with($key, 'phase_') || str_starts_with($key, 'mode_')) {
                $enums[$key] = get_string('collabui_' . $key, 'mod_mmogame');
            }
        }
        return ['messages' => $messages, 'enums' => $enums];
    }
}
