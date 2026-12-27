@mod @mod_mmogame @mmogame_collaboration @javascript
Feature: Collaborative voting starts and hides initial answers
  In order to answer independently before discussing
  As a participant
  I need the voting interface to hide submitted choices until all players vote

  Background:
    Given the following "courses" exist:
      | fullname | shortname |
      | Game course | C1 |
    And the following "mod_mmogame > browser games" exist:
      | course | name | mode |
      | C1 | Majority quiz | majority |
      | C1 | Unanimity quiz | unanimity |
    And I am on the "C1" "Course" page logged in as "admin"

  Scenario Outline: Start a two-player round and submit independent votes
    When I follow "<game>"
    Then I should see "Select group size and start."
    When I press "Start / resume"
    Then I should see "Submit initial answers independently."
    And ".mmogame-collab-game-panel:nth-child(1) .mmogame-collab-answer" "css_element" should exist
    And ".mmogame-collab-game-panel:nth-child(2) .mmogame-collab-answer" "css_element" should exist
    When I click on ".mmogame-collab-game-panel:nth-child(1) .mmogame-collab-answer:first-child" "css_element"
    Then I should see "Submitted" in the ".mmogame-collab-game-panel:nth-child(1)" "css_element"
    And ".mmogame-voting-selected" "css_element" should not exist
    And ".mmogame-voting-correct" "css_element" should not exist
    When I click on ".mmogame-collab-game-panel:nth-child(2) .mmogame-collab-answer:first-child" "css_element"
    Then I should see "Collective answer accepted."
    And ".mmogame-voting-correct" "css_element" should exist

    Examples:
      | game |
      | Majority quiz |
      | Unanimity quiz |
