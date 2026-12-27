@mod @mod_mmogame @mmogametype_pwn
Feature: Play PWN
  As a teacher
  I want to practise mental addition without a question bank

  Background:
    Given the following "courses" exist:
      | fullname                | shortname |
      | PWN browser course | PWNBROWSER |

  Scenario Outline: Review and start a round
    Given the following "mmogametype_pwn > browser games" exist:
      | course    | name                  | mode   |
      | PWNBROWSER | PWN browser game | <mode> |
    And I am on the "PWNBROWSER" "Course" page logged in as "admin"
    When I follow "PWN browser game"
    Then I should see "PWN – <label>"
    And I should see "Target sum"
    When I press "Playing"
    Then "Waiting" "button" should exist
    When I press "Waiting"
    Then "Playing" "button" should exist

    Examples:
      | mode          | label         |
      | aduel         | ADuel         |
      | alone         | Alone         |
      | classchallenge | ClassChallenge |
      | cooperative   | Cooperative   |
      | majority      | Majority      |
      | marathon      | Marathon      |
      | puzzle        | Puzzle        |
      | split         | Split         |
      | splitcoop     | SplitCoop     |
      | splitrace     | SplitRace     |
      | splitrelay    | SplitRelay    |
      | splitsurvival | SplitSurvival |
      | splitteamrace | SplitTeamRace |
      | sprint        | Sprint        |
      | step          | Step          |
      | unanimity     | Unanimity     |

  @javascript
  Scenario: Place a number and check the next turn
    Given the following "mmogametype_pwn > browser games" exist:
      | course    | name                  | mode  |
      | PWNBROWSER | PWN browser game | step  |
    And the following "users" exist:
      | username  | firstname | lastname | email                 |
      | pwnplayer | Word      | Builder  | pwnplayer@example.com |
    And the following "course enrolments" exist:
      | user      | course    | role    |
      | pwnplayer | PWNBROWSER | student |
    And I am on the "PWNBROWSER" "Course" page logged in as "admin"
    When I follow "PWN browser game"
    And I press "Playing"
    And I log out
    And I log in as "pwnplayer"
    And I open the PWN player gate for "PWN browser game"
    And I wait until ".pwn-start" "css_element" exists
    And I click on ".pwn-start" "css_element"
    And I wait until ".pwn-drop" "css_element" exists
    Then I should see "Turn 1"
    When I click on ".pwn-drop" "css_element"
    And I wait until "Turn 2" "text" exists
    Then I should see "Turn 2"
