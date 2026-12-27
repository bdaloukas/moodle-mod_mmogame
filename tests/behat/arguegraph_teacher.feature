@mod @mod_mmogame @mmogame_collaboration
Feature: ArgueGraph teacher controls and empty session history
  In order to prepare an ArgueGraph session
  As a teacher
  I need to access the teacher controls and history

  Background:
    Given the following config values are set as admin:
      | forcelogin | 0 |
    And the following "courses" exist:
      | fullname | shortname |
      | Game course | C1 |
    And the following "mod_mmogame > browser games" exist:
      | course | name | mode |
      | C1 | ArgueGraph quiz | arguegraph |
    And I am on the "C1" "Course" page logged in as "admin"

  Scenario: Open the teacher controls
    When I follow "ArgueGraph quiz"
    Then I should see "ArgueGraph — teacher control"
    And "Configure phase one" "button" should exist
    And "Session history" "link" should exist

  @javascript
  Scenario: Open an anonymous ArgueGraph station through the shared gate
    Given I log out
    When I open the legacy Quiz player gate for "ArgueGraph quiz"
    Then I wait until "#mmogame-arguegraph.mmogame-collab-arguegraph" "css_element" exists
    And I wait until "Waiting for teacher configuration." "text" exists

  Scenario: Inspect empty history and return to teacher controls
    When I follow "ArgueGraph quiz"
    And I follow "Session history"
    Then I should see "No saved sessions."
    And I follow "Back to teacher control"
    And "Configure phase one" "button" should exist


  @javascript
  Scenario: Configure a fixed-count session and inspect saved history
    When I follow "ArgueGraph quiz"
    And I set the field "arg-questions" to "2"
    And I press "Configure phase one"
    Then I should see "Stations: 0/2"
    And I should see "Answers: 0/8"
    And I follow "Session history"
    And I should see "Saved sessions: 1"
    And I should not see "No saved sessions."

  @javascript
  Scenario: Configure a flexible session
    When I follow "ArgueGraph quiz"
    And I set the field "arg-questions" to "0"
    And I press "Configure phase one"
    Then I should see "Stations: 0/2"
    And I should see "Answers: 0"
    And I should not see "Answers: 0/8"
    And I should not see "Completed players:"

  @javascript
  Scenario: Reject a fixed-count session with insufficient questions
    When I follow "ArgueGraph quiz"
    And I set the field "arg-questions" to "3"
    And I press "Configure phase one"
    Then I should see "Request not completed. Check the number of eligible questions, station count, phase and current revision."
    And "Configure phase one" "button" should exist
    And I follow "Session history"
    And I should see "No saved sessions."

  @javascript
  Scenario: Cancel a session and retain its history after restarting
    When I follow "ArgueGraph quiz"
    And I set the field "arg-questions" to "2"
    And I press "Configure phase one"
    Then I should see "Stations: 0/2"
    When I set the field "arg-abort-reason" to "Time limit"
    And I set the field "confirmexception" to "1"
    And I press "Cancel session before collaboration"
    Then I should see "Session cancelled before collaboration. Initial responses are preserved. No final scores are available."
    And "Initial responses CSV" "button" should exist
    When I set the field "confirmrestart" to "1"
    And I press "Start a new session"
    Then "Configure phase one" "button" should exist
    And I follow "Session history"
    And I should see "Saved sessions: 1"
    And "View results" "link" should exist
    When I follow "View results"
    Then I should see "Read-only report from the saved session."
    And "Initial responses CSV" "button" should exist
    And I follow "Back to session history"
    Then I should see "Saved sessions: 1"
    When I follow "View results"
    And I set the field "confirmdelete" to "1"
    And I press "Delete saved session"
    Then I should see "Saved session deleted."
    And I should see "No saved sessions."
