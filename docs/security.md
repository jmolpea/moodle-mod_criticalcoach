# Security and privacy controls

Where each control lives, so that a reviewer can check it against the code. It follows the OWASP Top
10:2025 and the nine practices of Moodle's security guidelines. Version reviewed: 0.2.1 (2026121001).

## What the plugin is

- Activity module. No public endpoint, no webhook, no token in a URL, no shell command, no Composer or
  npm dependency at run time, no code downloaded at run time.
- Entry points: `view.php`, `attempt.php`, `report.php`, `reindex.php`, `index.php`, four external
  functions (`classes/external/`), `criticalcoach_pluginfile()` in `lib.php`, two ad hoc tasks and one
  scheduled task (`classes/task/`).
- Outbound connections: only to the AI provider chosen by the administrator (OpenAI-compatible,
  Anthropic or Google Gemini), for chat and, optionally, embeddings.

## OWASP Top 10:2025

| Category | Control | Where |
| --- | --- | --- |
| A01 Broken access control | Every page loads the record, derives course and module from it, calls `require_login($course, …, $cm)` and requires a capability in the module context. Chat services accept only the caller's own attempt. Tutors see only participants of groups they can access. Files are served by capability and by ownership. | `view.php`, `attempt.php`, `report.php`, `reindex.php`, `classes/external/helper.php` (`check`), `classes/local/report.php` (`can_see_user`), `lib.php` (`criticalcoach_pluginfile`) |
| A02 Security misconfiguration | No diagnostic endpoint. Nothing is sent to a provider until a key is set. Participants get fixed error messages; provider detail goes to the server log only. Teachers choose models only from the administrator's list. | `classes/external/helper.php` (`advance`), `classes/local/log.php`, `classes/ai/factory.php` (`allowed_models`) |
| A03 Supply chain | No third-party library is bundled or downloaded. Code adapted from other plugins is listed file by file. | `docs/reuse-analysis.md` |
| A04 Cryptographic failures | API keys are stored with `admin_setting_encryptedpassword` and never written to the repository, the log or a page. Moodle's `curl` class is used with its default certificate checks; no option disables TLS. The OpenAI-compatible address must be `https`. | `settings.php`, `classes/ai/provider/base.php` (`decrypt`, `post`), `classes/ai/provider/openai_compatible.php` (`base_url`) |
| A05 Injection | Database access only through the DML API with placeholders. No superglobals; parameters are typed with `required_param`/`optional_param` or external function definitions. Templates use escaped `{{ }}` only; JavaScript writes text through templates, never `innerHTML`. Text of participants and documents is delimited and neutralised before it enters a prompt. | whole plugin; `templates/`, `amd/src/chat.js`, `classes/local/prompt_guard.php` |
| A06 Insecure design | The server, not the model, runs the conversation and counts questions. State-changing requests need `sesskey`: forms, bulk approval (POST), re-indexing. Deleting data goes through Moodle's own confirmed flows (delete activity, course reset, privacy requests). Limits per user and per site on AI calls. | `classes/local/conversation.php`, `report.php`, `reindex.php`, `classes/ai/provider/base.php` (`count_call`) |
| A07 Authentication failures | Every entry point requires a Moodle session. No alternative credential exists. | all entry points |
| A08 Integrity failures | The answer of the AI is treated as untrusted data: a grade is accepted only as JSON with a number from 0 to 100, texts are cut to size, a question that rewrites the work or talks about grades is discarded. Uploaded documents are parsed in PHP with size caps; no XML parser with external entities, no `unserialize`. Restore remaps users, attempts and course modules. | `classes/local/grading.php` (`ask_ai`), `classes/local/output_guard.php`, `classes/rag/extractor.php`, `classes/rag/pdf_text.php`, `backup/moodle2/` |
| A09 Logging | Events: module viewed, list of instances viewed, conversation started and finished, conversation of a participant viewed, work file downloaded by another person, report viewed, grade published. Grade changes by tutors are also kept in `criticalcoach_grade_log`. | `classes/event/`, `classes/local/grading.php` (`approve`, `log_published`) |
| A10 Exceptional conditions | The AI is called before anything is written, so a failure leaves the attempt as it was and the chat offers to retry. Writes of a turn share a transaction. A failed AI grading is counted, retried by a scheduled task and, after three failures, handed to a tutor, who is notified. Indexing errors are stored and shown to the teacher. | `classes/local/conversation.php`, `classes/local/grading.php` (`run_ai`), `classes/task/retry_grading.php`, `classes/rag/indexer.php` |

## Moodle security guidelines

| Practice | Status |
| --- | --- |
| 1. Authenticate the user | `require_login` or `require_course_login` in every page; `validate_context` in every external function; `require_login` in `criticalcoach_pluginfile`. |
| 2. Verify course and module access | Course and module are derived from the requested record, never taken from a second parameter. |
| 3. Check permissions | `mod/criticalcoach:view`, `:submit`, `:viewreports`, `:grade`, and `moodle/course:manageactivities` for re-indexing and the documents of the activity. |
| 4. Don't trust any input | Typed parameters, forms with `sesskey`, closed lists for decisions, modes and models. |
| 5. Clean and escape output | `format_string`, `format_text`/`format_module_intro`, escaped Mustache variables. |
| 6. Escape before storing | DML API only. |
| 7. Shell commands | None. |
| 8. Log every request | See A09. |
| 9. Other good practice | Typed signatures, no global state besides Moodle's, `core_text` for text of users (byte functions only on binary PDF data), tests with accented Spanish and Portuguese text (no test with non-Latin scripts yet). |

## Privacy

- Personal data stored: see "Data kept in the site and for how long" in `README.md` and
  `docs/database.md`. `classes/privacy/provider.php` declares every table and field, the user
  preference, the files, and the external recipients (AI provider, browser speech service and, when the site switches it on, the OpenAI voice), and
  implements export and deletion by user, by list of users and by context.
- Sent to the AI provider: the work, the conversation and fragments of the activity's documents. Not
  sent: name, e-mail, user id or any profile field.
- Retention: no expiry of its own; data follows the activity, the course reset and Moodle's privacy
  tools.
- Automated decision: only in the grading mode "Automatic by AI". Every other mode needs a tutor to
  publish the grade.

The plugin talks to a third party and can grade automatically, so an institution should have its own
legal review of the provider agreement and of the grading mode it allows. That review is outside the
code.

## Known limits

- The counters of the rate limit are read and written without a lock; under heavy concurrency a few
  calls above the limit can pass.
- The access rules of the pages (`attempt.php`, `report.php`, `criticalcoach_pluginfile`) are covered by
  tests of the functions they call and of the external functions, not by a test that requests each page
  as an unauthorised user.
- The output check on the AI works on patterns (see `docs/ai-behaviour.md`).
