@mod @mod_mmogame @mmogametype_syllable @mmogame_wordgames
Feature: Assemble words with Syllable
  As a teacher
  I want to verify how answers are divided before my pupils play

  Background:
    Given the following "courses" exist:
      | fullname                | shortname |
      | Syllable browser course | SYBROWSER |

  Scenario Outline: Review and start a round
    Given the following "mmogametype_syllable > browser games" exist:
      | course    | name                  | mode   |
      | SYBROWSER | Syllable browser game | <mode> |
    And I am on the "SYBROWSER" "Course" page logged in as "admin"
    When I follow "Syllable browser game"
    Then I should see "Syllable – <label>"
    And I should see "Preview the words and syllable breaks"
    When I press "Playing"
    Then "Waiting" "button" should exist
    When I press "Waiting"
    Then "Playing" "button" should exist

    Examples:
      | mode          | label         |
      | alone         | Alone         |
      | aduel         | ADuel         |
      | split         | Split         |
      | splitrace     | SplitRace     |
      | cooperative   | Cooperative   |
      | splitrelay    | SplitRelay    |
      | splitteamrace | SplitTeamRace |

  @javascript @mmogame_wordgames_player
  Scenario: Pick an unaccented uppercase syllable and undo it
    Given the following "mmogametype_syllable > browser games" exist:
      | course    | name                  | mode  |
      | SYBROWSER | Syllable browser game | alone |
    And the following "users" exist:
      | username  | firstname | lastname | email                 |
      | sylplayer | Word      | Builder  | sylplayer@example.com |
    And the following "course enrolments" exist:
      | user      | course    | role    |
      | sylplayer | SYBROWSER | student |
    And I am on the "SYBROWSER" "Course" page logged in as "admin"
    When I follow "Syllable browser game"
    And I press "Playing"
    And I log out
    And I log in as "sylplayer"
    And I open the Syllable player gate for "Syllable browser game"
    And I wait until ".syl-start" "css_element" exists
    And I click on ".syl-start" "css_element"
    And I wait until ".syl-tray" "css_element" exists
    Then I should see "ΜΠΑ" in the ".syl-tray" "css_element"
    And I should see "ΝΑ" in the ".syl-tray" "css_element"
    And I should not see "ΝΆ" in the ".syl-tray" "css_element"
    When I click on ".syl-tile:first-child" "css_element"
    Then ".syl-answer .syl-filled" "css_element" should exist
    When I click on ".syl-undo" "css_element"
    Then ".syl-answer .syl-filled" "css_element" should not exist
