# Database schema

Eight tables, all prefixed `criticalcoach`. The schema is defined in `db/install.xml`; changes go through
`db/upgrade.php` with a savepoint per step.

```
criticalcoach 1 ── n criticalcoach_blocks
criticalcoach 1 ── n criticalcoach_chunks
criticalcoach 1 ── n criticalcoach_attempts 1 ── n criticalcoach_messages
                                            1 ── n criticalcoach_decisions
                                            1 ── 1 criticalcoach_grades 1 ── n criticalcoach_grade_log
```

## `criticalcoach`: one row per activity

| Field | Meaning |
| --- | --- |
| `course`, `name`, `intro`, `introformat` | Standard activity fields |
| `coachinstructions` | Context and tone set by the teacher |
| `questionorder` | `importance` or `teacher` |
| `maxquestions` | Number of critical questions (1 to 20, default 5) |
| `rubrictext` | Optional rubric, indexed with the documents |
| `model` | Model chosen for the activity; empty or null for the default of the site |
| `langmode`, `fixedlang` | `fixed` with a language code, or `participant` |
| `disclaimer` | Opening notice |
| `worksource` | `both`, `text` or `file` |
| `importcmid` | Course module to import the work from, or 0 |
| `closingmessage`, `nextcmid` | Closing text and next activity |
| `allowmic`, `readaloud`, `autoplay` | Voice options |
| `avataralt` | Alternative text of the avatar (images are files) |
| `maxattempts` | 1, or 0 for unlimited |
| `grade` | Points (positive), scale (negative id) or 0 for none |
| `grademode` | `aireview`, `ai`, `manual` or `completion` |
| `gradingcriteria` | Criteria for the AI grade |
| `completionfinished` | Custom completion rule |
| `indexstatus`, `indexerror`, `indexhash`, `timeindexed` | State of the knowledge base: `pending`, `ready` or `error`; message for the teacher; hash of the indexed sources |
| `timecreated`, `timemodified` | Timestamps |

## `criticalcoach_blocks`: critical question blocks

`criticalcoachid`, `focus` (short name shown to the participant), `guidance` (for the AI), `sortorder`.

## `criticalcoach_chunks`: fragments of the knowledge base

`criticalcoachid`, `document` (file name, or `rubric`), `position` (order within the document), `content`,
`embedding` (packed 32-bit floats in base64, or null in lexical mode), `embeddingmodel`, `timecreated`.

Every query filters by `criticalcoachid`: fragments never cross activities. They are deleted with the
activity and replaced as a whole on each indexing run.

## `criticalcoach_attempts`: one row per attempt

| Field | Meaning |
| --- | --- |
| `criticalcoachid`, `userid`, `attempt` | Unique together; `attempt` starts at 1 |
| `status` | `inprogress` or `finished` |
| `phase` | Where the conversation is: `pendingquestion`, `answer`, `pendingfollowup`, `followup`, `decision`, `pendingadvance`, `finished` |
| `currentquestion`, `totalquestions` | Progress |
| `plan` | JSON list with the block id of each question |
| `worktext`, `worksource` | The work as text, and where it came from |
| `lang` | Language of the fixed texts |
| `tokensin`, `tokensout` | Tokens used by the AI calls of the attempt |
| `timestarted`, `timefinished`, `timemodified` | Timestamps |

## `criticalcoach_messages`: the transcript

`attemptid`, `role` (`coach` or `participant`), `kind` (`question`, `followup`, `answer`,
`decisionprompt`, `decision`, `reaction`, `summary`), `questionnumber`, `content`, `timecreated`.

## `criticalcoach_decisions`: one row per question

`attemptid` and `questionnumber` (unique together), `blockid` (null if the block was deleted later),
`focus` (copied from the block when the decision was taken), `decision` (`accept`, `adapt`, `reject`,
`unresolved`), `reason` (required for `reject`), `note` (planned change), `noteauthor` (`participant` or
`coach`), `timecreated`.

## `criticalcoach_grades`: one row per graded attempt

| Field | Meaning |
| --- | --- |
| `attemptid` (unique), `criticalcoachid`, `userid` | What is graded |
| `status` | `pendingai` → `proposed` → `approved`, or `manual` → `approved` |
| `aigrade`, `aifeedback`, `aicriteria` | Proposal of the AI; `aicriteria` is JSON with criterion, score and justification |
| `aiattempts`, `timeai` | Failed tries so far, and when the AI graded |
| `finalgrade`, `finalfeedback` | What is published |
| `reviewerid`, `timereviewed` | Tutor who approved or changed it |
| `timecreated`, `timemodified` | Timestamps |

Only rows with status `approved` reach the gradebook.

## `criticalcoach_grade_log`: history of the review

`gradeid`, `userid` (tutor), `action` (`approve`, `modify`, `manual`), `aigrade`, `oldgrade`, `newgrade`,
`timecreated`. Rows are only inserted.

## Files

| Area | Item id | Content |
| --- | --- | --- |
| `intro` | 0 | Files of the description |
| `knowledge` | 0 | Documents of the knowledge base |
| `avataridle`, `avatartalking` | 0 | Avatar images |
| `work` | attempt id | File uploaded by the participant |

## Other storage

- User preference `mod_criticalcoach_autoread`: whether questions are read aloud automatically.
- Cache `ratelimit` (application): counters of AI calls per minute.
- Plugin settings (`config_plugins`): provider, encrypted keys, models and limits.
