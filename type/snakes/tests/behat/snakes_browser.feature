@mod @mod_mmogame @mmogametype_snakes @mmogame_wordgames
Feature: Play Snakes and Ladders
  As a teacher
  I want to use questions to move a playing piece

  Background:
    Given the following "courses" exist:
      | fullname                | shortname |
      | Snakes browser course | SNKBROWSER |

  Scenario Outline: Review and start a round
    Given the following "mmogametype_snakes > browser games" exist:
      | course    | name                  | mode   |
      | SNKBROWSER | Snakes browser game | <mode> |
    And I am on the "SNKBROWSER" "Course" page logged in as "admin"
    When I follow "Snakes browser game"
    Then I should see "Snakes and Ladders – <label>"
    And I should see "Preview questions and solutions"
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
  Scenario: Answer and advance to the next turn
    Given the following "mmogametype_snakes > browser games" exist:
      | course    | name                  | mode  |
      | SNKBROWSER | Snakes browser game | alone |
    And the following "users" exist:
      | username  | firstname | lastname | email                 |
      | snkplayer | Word      | Builder  | snkplayer@example.com |
    And the following "course enrolments" exist:
      | user      | course    | role    |
      | snkplayer | SNKBROWSER | student |
    And I am on the "SNKBROWSER" "Course" page logged in as "admin"
    When I follow "Snakes browser game"
    And I press "Playing"
    And I log out
    And I log in as "snkplayer"
    And I open the Snakes player gate for "Snakes browser game"
    And I wait until ".snk-start" "css_element" exists
    And I click on ".snk-start" "css_element"
    And I wait until ".snk-answer" "css_element" exists
    Then I should see "What is two plus three?"
    When I press "Five"
    And I wait until ".snk-review" "css_element" exists
    Then I should see "Correct"
    When I click on ".snk-next" "css_element"
    Then I should see "Question 2"
