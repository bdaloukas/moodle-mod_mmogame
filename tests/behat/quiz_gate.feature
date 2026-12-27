@mod @mod_mmogame @javascript @mmogame_quiz_gate
Feature: Legacy Quiz gates use Moodle translations and admit the selected identity
  In order to enter Quiz Alone and ADuel from a player link
  As a participant
  I need the nickname, palette and avatar controls to load without WordPress or a mandatory Moodle session

  Background:
    Given the following config values are set as admin:
      | forcelogin | 0 |
    And the following "courses" exist:
      | fullname | shortname |
      | Quiz gate course | QUIZGATE |
    And the following "users" exist:
      | username | firstname | lastname | email |
      | quizplayer | Quiz | Player | quizplayer@example.com |
    And the following "course enrolments" exist:
      | user | course | role |
      | quizplayer | QUIZGATE | student |

  Scenario Outline: An anonymous GUID player receives palette and avatar choices
    Given the following "mod_mmogame > browser games" exist:
      | course | name | mode | kinduser |
      | QUIZGATE | Quiz GUID gate | <mode> | guid |
    And I am on the "QUIZGATE" "Course" page logged in as "admin"
    And I log out
    When I open the legacy Quiz player gate for "Quiz GUID gate"
    And I wait until "#mmogame-legacy-root .mmogame-gate-name" "css_element" exists
    Then "#mmogame-legacy-root .mmogame-gate-palette-label" "css_element" should exist
    And I wait until "#mmogame-legacy-root .mmogame-color" "css_element" exists
    And I wait until "#mmogame-legacy-root .mmogame-avatar" "css_element" exists
    Then "#mmogame-legacy-root .mmogame-avatar" "css_element" should exist

    Examples:
      | mode |
      | alone |
      | aduel |

  Scenario Outline: An enrolled Moodle player receives palette and avatar choices
    Given the following "mod_mmogame > browser games" exist:
      | course | name | mode | kinduser |
      | QUIZGATE | Quiz account gate | <mode> | moodle |
    And I am on the "QUIZGATE" "Course" page logged in as "admin"
    And I log out
    And I log in as "quizplayer"
    When I open the legacy Quiz player gate for "Quiz account gate"
    And I wait until "#mmogame-legacy-root .mmogame-gate-name" "css_element" exists
    Then "#mmogame-legacy-root .mmogame-gate-palette-label" "css_element" should exist
    And I wait until "#mmogame-legacy-root .mmogame-color" "css_element" exists
    And I wait until "#mmogame-legacy-root .mmogame-avatar" "css_element" exists
    Then "#mmogame-legacy-root .mmogame-avatar" "css_element" should exist

    Examples:
      | mode |
      | alone |
      | aduel |

  @mmogame_split_nine
  Scenario: A Quiz Split station opens nine player panels
    Given the following "mod_mmogame > browser games" exist:
      | course | name | mode | kinduser |
      | QUIZGATE | Quiz nine seats | split | moodle |
    And I am on the "QUIZGATE" "Course" page logged in as "admin"
    And I log out
    And I log in as "quizplayer"
    When I open the legacy Quiz player gate for "Quiz nine seats"
    And I wait until "#mmogame-legacy-root .mmogame-select-split option[value='9']" "css_element" exists
    And I choose "9" players in the legacy Split gate
    And I wait until "#mmogame-legacy-root .mmogame-area > .mmogame-split:nth-child(9)" "css_element" exists
    Then "#mmogame-legacy-root .mmogame-area > .mmogame-split:nth-child(9)" "css_element" should exist
    And "#mmogame-legacy-root .mmogame-area > .mmogame-split:nth-child(10)" "css_element" should not exist
    And "#mmogame-legacy-root .mmogame-select-split option[value='10']" "css_element" should not exist
