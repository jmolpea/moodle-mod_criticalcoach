@mod @mod_criticalcoach @javascript
Feature: A teacher configures the critical coach
  In order to adapt the coach to my course
  As a teacher
  I need to edit the settings of the activity and choose its AI model

  Background:
    Given the following "users" exist:
      | username | firstname | lastname | email                |
      | teacher1 | Terry     | Tutor    | teacher1@example.com |
    And the following "courses" exist:
      | fullname | shortname |
      | Course 1 | C1        |
    And the following "course enrolments" exist:
      | user     | course | role           |
      | teacher1 | C1     | editingteacher |
    And the following config values are set as admin:
      | provider         | anthropic  | mod_criticalcoach |
      | anthropic_model  | model-base | mod_criticalcoach |
      | anthropic_models | model-fast | mod_criticalcoach |
    And the following "activities" exist:
      | activity      | course | name            | maxquestions | blocks         |
      | criticalcoach | C1     | Critical review | 2            | Evidence;Scope |

  Scenario: The teacher chooses one of the models the site offers
    Given I am on the "Critical review" "criticalcoach activity editing" page logged in as teacher1
    Then the "AI model" select box should contain "Site default (Anthropic: model-base)"
    And the "AI model" select box should contain "model-fast"
    When I set the field "AI model" to "model-fast"
    And I set the field "Maximum number of questions" to "3"
    And I press "Save and display"
    Then I should see "Critical review"
    When I am on the "Critical review" "criticalcoach activity editing" page
    Then the field "AI model" matches value "model-fast"
    And the field "Maximum number of questions" matches value "3"
    And the field "Focus or criterion" matches value "Evidence"
