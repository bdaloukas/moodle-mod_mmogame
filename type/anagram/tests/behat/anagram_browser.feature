@mod @mod_mmogame @mmogametype_anagram @mmogame_wordgames
Feature: Anagram teacher controls and player entry
  In order to prepare a word game
  As a teacher
  I need to manage the game and open its player screen

  Background:
    Given the following "courses" exist:
      | fullname | shortname |
      | Anagram browser course | ANBROWSER |

  Scenario Outline: Start and pause an Anagram mode
    Given the following "mmogametype_anagram > browser games" exist:
      | course | name | mode |
      | ANBROWSER | Anagram browser game | <mode> |
    And I am on the "ANBROWSER" "Course" page logged in as "admin"
    When I follow "Anagram browser game"
    Then I should see "Anagram - <label>"
    And I should see "Waiting to start"
    And I should see "Url for playing"
    When I press "Start"
    Then "Pause" "button" should exist
    When I press "Pause"
    Then I should see "Waiting to start"
    And "Start" "button" should exist

    Examples:
      | mode | label |
      | alone | Alone |
      | aduel | ADuel |
      | split | Split |
      | splitrace | Split Race |
      | splitcoop | Split Coop |
      | splitrelay | Split Relay |
      | unanimity | Unanimity |
      | majority | Majority |
      | splitteamrace | Split Team Race |

  @javascript @mmogame_wordgames_player
  Scenario: An Anagram player opens a puzzle and selects a tile
    Given the following "mmogametype_anagram > browser games" exist:
      | course | name | mode |
      | ANBROWSER | Anagram browser game | alone |
    And the following "users" exist:
      | username | firstname | lastname | email |
      | wordplayer | Word | Player | wordplayer@example.com |
    And the following "course enrolments" exist:
      | user | course | role |
      | wordplayer | ANBROWSER | student |
    And I am on the "ANBROWSER" "Course" page logged in as "admin"
    When I follow "Anagram browser game"
    And I press "Start"
    And I log out
    And I log in as "wordplayer"
    And I open the Anagram player gate for "Anagram browser game"
    And I wait until ".an-choice" "css_element" exists
    Then ".an-choice" "css_element" should exist
    When I click on ".an-start" "css_element"
    And I wait until ".an-clue" "css_element" exists
    Then I should see "Browser clue" in the ".an-clue" "css_element"
    And ".an-bank .an-tile" "css_element" should exist
    When I click on ".an-bank .an-tile:first-child" "css_element"
    Then ".an-answer button.an-tile" "css_element" should exist
