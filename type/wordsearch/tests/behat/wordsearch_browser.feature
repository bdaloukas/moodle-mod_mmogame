@mod @mod_mmogame @mmogametype_wordsearch @mmogame_wordgames
Feature: WordSearch teacher controls and player entry
  In order to prepare a word game
  As a teacher
  I need to manage the game and open its player screen

  Background:
    Given the following "courses" exist:
      | fullname | shortname |
      | WordSearch browser course | WSBROWSER |

  Scenario Outline: Start and stop a WordSearch mode
    Given the following "mmogametype_wordsearch > browser games" exist:
      | course | name | mode |
      | WSBROWSER | WordSearch browser game | <mode> |
    And I am on the "WSBROWSER" "Course" page logged in as "admin"
    When I follow "WordSearch browser game"
    Then I should see "WordSearch – <label> · Period 1 · Waiting"
    And I should see "4" in the "Usable words" "table_row"
    And "Open the game" "link" should exist
    When I press "Playing"
    Then I should see "WordSearch – <label> · Period 1 · Playing"
    When I press "Waiting"
    Then I should see "WordSearch – <label> · Period 1 · Waiting"

    Examples:
      | mode | label |
      | alone | Alone |
      | aduel | ADuel |
      | split | Split |
      | splitrace | SplitRace |
      | cooperative | Cooperative |
      | splitrelay | SplitRelay |
      | splitteamrace | SplitTeamRace |

  @javascript
  Scenario: A WordSearch player opens a letter grid
    Given the following "mmogametype_wordsearch > browser games" exist:
      | course | name | mode |
      | WSBROWSER | WordSearch browser game | alone |
    And the following "users" exist:
      | username | firstname | lastname | email |
      | wordplayer | Word | Player | wordplayer@example.com |
    And the following "course enrolments" exist:
      | user | course | role |
      | wordplayer | WSBROWSER | student |
    And I am on the "WSBROWSER" "Course" page logged in as "admin"
    When I follow "WordSearch browser game"
    And I press "Playing"
    And I log out
    And I log in as "wordplayer"
    And I open the WordSearch player gate for "WordSearch browser game"
    And I wait until ".ws-start" "css_element" exists
    Then ".ws-choices button[aria-pressed='true']" "css_element" should exist
    When I click on ".ws-start" "css_element"
    And I wait until ".ws-grid .ws-cell" "css_element" exists
    Then ".ws-grid .ws-cell" "css_element" should exist
    And I should see "Browser clue" in the ".ws-clues" "css_element"
