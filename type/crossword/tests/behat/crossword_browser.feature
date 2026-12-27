@mod @mod_mmogame @mmogametype_crossword @mmogame_wordgames
Feature: Crossword teacher controls and player entry
  In order to prepare a word game
  As a teacher
  I need to manage the game and open its player screen

  Background:
    Given the following "courses" exist:
      | fullname | shortname |
      | Crossword browser course | CWBROWSER |

  Scenario Outline: Start and stop a Crossword mode
    Given the following "mmogametype_crossword > browser games" exist:
      | course | name | mode |
      | CWBROWSER | Crossword browser game | <mode> |
    And I am on the "CWBROWSER" "Course" page logged in as "admin"
    When I follow "Crossword browser game"
    Then I should see "Crossword - <label>"
    And I should see "4" in the "Eligible distinct words" "table_row"
    And "Open player screen" "link" should exist
    When I press "Playing"
    Then I should see "Playing" in the "Game status" "table_row"
    When I press "Waiting"
    Then I should see "Waiting" in the "Game status" "table_row"

    Examples:
      | mode | label |
      | alone | Alone |
      | aduel | ADuel |
      | split | Split |
      | splitrace | SplitRace |
      | cooperative | Cooperative |

  @javascript @mmogame_wordgames_player
  Scenario: A Crossword player opens a connected grid
    Given the following "mmogametype_crossword > browser games" exist:
      | course | name | mode |
      | CWBROWSER | Crossword browser game | alone |
    And the following "users" exist:
      | username | firstname | lastname | email |
      | wordplayer | Word | Player | wordplayer@example.com |
    And the following "course enrolments" exist:
      | user | course | role |
      | wordplayer | CWBROWSER | student |
    And I am on the "CWBROWSER" "Course" page logged in as "admin"
    When I follow "Crossword browser game"
    And I press "Playing"
    And I log out
    And I log in as "wordplayer"
    And I open the Crossword player gate for "Crossword browser game"
    And I wait until ".cw-choice" "css_element" exists
    Then ".cw-choice" "css_element" should exist
    When I click on ".cw-start" "css_element"
    And I wait until ".cw-grid .cw-cell" "css_element" exists
    Then ".cw-grid .cw-cell" "css_element" should exist
    And I should see "Browser clue" in the ".cw-clue" "css_element"
    And ".cw-check" "css_element" should exist
