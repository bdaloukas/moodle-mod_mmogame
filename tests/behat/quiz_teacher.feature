@mod @mod_mmogame
Feature: Teachers can open the quiz game management page
  In order to prepare a game for learners
  As a teacher
  I need to see the correct activity management page and its play link

  Background:
    Given the following "courses" exist:
      | fullname | shortname |
      | Game course | C1 |
    And the following "mod_mmogame > browser games" exist:
      | course | name | mode |
      | C1 | Solo quiz | alone |
      | C1 | Split quiz | split |
      | C1 | Duel quiz | aduel |

  Scenario Outline: Open a quiz management page
    Given I am on the "C1" "Course" page logged in as "admin"
    When I follow "<game>"
    Then I should see "<game>"
    And I should see "Url for playing"

    Examples:
      | game |
      | Solo quiz |
      | Split quiz |
      | Duel quiz |
