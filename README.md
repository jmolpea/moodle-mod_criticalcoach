# AI Critical Coach (mod_criticalcoach)

A Moodle activity in which an AI acts as a "critical friend". A participant submits a piece of work and
the coach asks a limited number of critical questions about its substance, one at a time, based only on
the documents the teacher uploaded and on the work itself. After each question the participant answers
and decides: accept the observation, adapt the work, reject it with a reason, or leave it unresolved.

The coach never rewrites, corrects or completes the work. It asks; the participant decides.

- Moodle 4.5 to 5.3
- PHP 8.1 or later (as required by each Moodle version)
- PostgreSQL, MySQL or MariaDB
- No Composer dependencies

Maturity: alpha (0.1.0).

## What it does

**For teachers**

- Coach instructions, and blocks of critical questions (a focus and guidance for the AI in each).
- Questions ordered by importance for each work, or in the teacher's order; a maximum number of questions.
- A knowledge base per activity: PDF, DOCX, TXT or MD documents and an optional rubric, indexed in the
  background. The coach uses nothing else.
- Work pasted, uploaded, or imported from an assignment.
- Optional dictation and reading aloud (browser speech, or an OpenAI voice if the site switches it on), optional avatar.
- Grading: none, by completion, manual, automatic by AI, or AI with tutor review. In the last mode the
  AI proposes a grade with a justification per criterion and nothing is published until a tutor approves
  or changes it.
- A report with every participant's status, transcript, work and decisions, and the history of grade
  changes. It respects separate groups.
- Completion rule: the participant has completed the conversation.

**For participants**

- A single-column chat that works with keyboard and screen reader.
- One question at a time, at most one follow-up, then four decision buttons.
- A closing summary: focus → decision → planned change, with unresolved points listed apart.

## Installation

1. Copy this folder to `mod/criticalcoach` in your Moodle (in Moodle 5.1 and later, `public/mod/criticalcoach`).
2. Visit *Site administration > Notifications* to finish the installation.
3. Go to *Site administration > Plugins > Activity modules > AI Critical Coach* and choose the AI
   provider, its API key and its model.
4. Optionally list, for that provider, the models teachers may choose in each activity. Without a
   list every activity uses the default model.

## Configuration

**AI provider.** OpenAI (or any service that speaks its API, through the base URL), Anthropic or Google
Gemini. Keys are stored encrypted. Until a provider is configured, participants cannot start.

**Knowledge base.** With an OpenAI or Gemini key the documents are indexed with embeddings and retrieved
by meaning. Without one, fragments are found by matching words, with no external call. Settings: number
of fragments per turn (default 6), fragment size and overlap, and an option to send small knowledge bases
whole.

**Natural voice (optional).** By default the browser of each participant reads the coach messages
aloud. With "Read aloud with an OpenAI voice" the site reads them with an OpenAI audio model instead
(settings: model, default `gpt-audio-1.5`, and voice). It needs the OpenAI API key, whatever provider
writes the coach turns, and each message listened to is charged once to that account.

**Limits.** Characters of the work sent to the AI, tokens per answer, timeout, and AI calls per minute
per user and for the whole site.

**Cron.** Indexing and AI grading run in ad hoc tasks, and failed gradings are retried by a scheduled
task. Moodle's cron must be running.

## Data sent outside the site

Each AI call sends to the configured provider: the fixed rules of the coach, the teacher's instructions,
fragments of the activity's documents, the participant's work and the conversation so far. Names and
other profile data are not sent. Dictation and reading aloud use the browser's own speech service; the
plugin does not send audio anywhere. If the administrator switches on the natural voice, the text of
each coach message a participant listens to is also sent to OpenAI, and the audio it returns is kept
with the attempt and deleted with it. The Privacy API implementation declares all of it and supports
export and deletion.

## Data kept in the site and for how long

The plugin stores, for each participant: the text of the submitted work and its file, the conversation,
the decisions, the AI's proposed grade with its justification, the final grade and who reviewed it. It
does not copy names, e-mail addresses, IP addresses or device data.

There is no automatic expiry: the data is kept until the activity or the course is deleted, the course
is reset with "Delete all conversations and their grades", or the data of a user is deleted through Moodle's privacy tools
(*Site administration > Users > Privacy and policies > Data requests*, or the site's data retention
settings, which the plugin honours). Deleting a participant removes their work, files, conversations,
decisions and grades. Deleting a tutor keeps the grades they published, without the reference to the
tutor, and removes their entries from the history of grade changes.

With the grading mode "Automatic by AI" a grade is published without human review. The other modes
keep a person in the loop. Choose the mode according to your institution's rules on automated decisions.

Reading a participant's conversation, downloading their work file, opening the report and publishing a
grade leave events in Moodle's log. `docs/security.md` maps the plugin's controls to the OWASP Top 10
and to Moodle's security guidelines.

## Languages

The plugin includes English (`lang/en`), Spanish (`lang/es`) and Brazilian Portuguese (`lang/pt_br`).
Moodle shows each user the strings of their own language when that language is installed in the site.
The coach itself writes in the language set in the activity, or in the language the participant writes in.

## Documentation

- [`docs/example-instance.md`](docs/example-instance.md): a complete example activity with five blocks.
- [`docs/ai-behaviour.md`](docs/ai-behaviour.md): the rules of the coach and how they are enforced.
- [`docs/database.md`](docs/database.md): the database schema.
- [`docs/decisions.md`](docs/decisions.md): design decisions.
- [`docs/reuse-analysis.md`](docs/reuse-analysis.md): what was adapted from earlier plugins.
- [`CHANGES.md`](CHANGES.md): release notes and what is pending.

## Development

Tests use a simulated AI and never call a real provider.

```
php admin/tool/phpunit/cli/init.php
vendor/bin/phpunit --testsuite mod_criticalcoach_testsuite

php admin/tool/behat/cli/init.php
vendor/bin/behat --config <behat dataroot>/behatrun/behat/behat.yml --tags=@mod_criticalcoach
```

JavaScript sources are in `amd/src`; build them with Moodle's `grunt amd`. Continuous integration runs
`moodle-plugin-ci` on Moodle 4.5 to 5.3 with PostgreSQL and MariaDB (`.github/workflows/ci.yml`).

## Plugin directory data

<!-- TODO-IDB: complete this block before publishing in the Moodle plugins directory. It is the only place with holder data. -->

| Field | Value |
| --- | --- |
| Copyright holder | Inter-American Development Bank (IDB) |
| Maintainer (Moodle.org account) | TODO-IDB |
| Contact | TODO-IDB |
| Source control URL | TODO-IDB |
| Issue tracker URL | TODO-IDB |
| Documentation URL | TODO-IDB |

## Licence

Copyright 2026 Inter-American Development Bank (IDB).

This program is free software: you can redistribute it and/or modify it under the terms of the GNU
General Public License as published by the Free Software Foundation, either version 3 of the License, or
(at your option) any later version. See [`LICENSE`](LICENSE).

Some files contain portions adapted from earlier GPL plugins; each of those files says so in its header
and they are listed in [`docs/reuse-analysis.md`](docs/reuse-analysis.md).
