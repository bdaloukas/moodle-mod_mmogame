@mod @mod_mmogame @mmogametype_hangman @mmogame_wordgames
Feature: Hangman teacher controls and player entry
  In order to prepare a word game
  As a teacher
  I need to manage the game and open its player screen

  Background:
    Given the following "courses" exist:
      | fullname | shortname |
      | Hangman browser course | HMBROWSER |

  Scenario Outline: Start and pause an independent or duel game
    Given the following "mmogametype_hangman > browser games" exist:
      | course | name | mode |
      | HMBROWSER | Hangman browser game | <mode> |
    And I am on the "HMBROWSER" "Course" page logged in as "admin"
    When I follow "Hangman browser game"
    Then I should see "<label>"
    And I should see "Available short-answer questions 4"
    And "Open game" "link" should exist
    When I press "Start game"
    Then "Pause" "button" should exist
    When I press "Pause"
    Then "Start game" "button" should exist

    Examples:
      | mode | label |
      | alone | Hangman · Alone / Split (1 or 2 players) |
      | aduel | Hangman · ADuel (asynchronous duel) |

  Scenario: Start and close a shared Step round
    Given the following "mmogametype_hangman > browser games" exist:
      | course | name | mode |
      | HMBROWSER | Hangman browser game | step |
    And I am on the "HMBROWSER" "Course" page logged in as "admin"
    When I follow "Hangman browser game"
    Then I should see "Hangman · Step (shared word)"
    And "Open game" "link" should exist
    When I press "Start game"
    Then I should see "Round 1"
    And "Close round and reveal word" "button" should exist
    When I press "Close round and reveal word"
    Then "Next round" "button" should exist
    When I press "Next round"
    Then I should see "Round 2"
    And "Close round and reveal word" "button" should exist

  @javascript @mmogame_wordgames_player
  Scenario: A Hangman player starts a word and guesses a letter
    Given the following "mmogametype_hangman > browser games" exist:
      | course | name | mode |
      | HMBROWSER | Hangman browser game | alone |
    And the following "users" exist:
      | username | firstname | lastname | email |
      | wordplayer | Word | Player | wordplayer@example.com |
    And the following "course enrolments" exist:
      | user | course | role |
      | wordplayer | HMBROWSER | student |
    And I am on the "HMBROWSER" "Course" page logged in as "admin"
    When I follow "Hangman browser game"
    And I press "Start game"
    And I log out
    And I log in as "wordplayer"
    And I open the Hangman player gate for "Hangman browser game"
    And I wait until ".hm-intro .hm-primary" "css_element" exists
    Then I should see "How many players on this device?"
    When I press "1 player"
    And I wait until ".hm-setup .hm-avatar[aria-pressed='true']" "css_element" exists
    Then I should see "Choose an avatar"
    And "#olg-hangman .hm-setup > button.hm-primary" "css_element" should exist
    When I click on "#olg-hangman .hm-setup > button.hm-primary" "css_element"
    Then a playable Hangman word should appear
    Then I should see "Browser clue" in the ".hm-clue" "css_element"
    And ".hm-word" "css_element" should exist
    When I click the Hangman letter "A"
    Then the Hangman letter "A" should be marked correct and disabled
    And I should see "A" in the ".hm-word" "css_element"
