# Changes

## 0.2.4 (2026121004), alpha

- Natural voice (optional, off by default): the site can read the coach messages aloud with an OpenAI
  audio model (`gpt-audio-1.5` through chat completions) instead of the voice of the browser. New site
  settings: "Read aloud with an OpenAI voice", "Voice model" and "Voice". The audio is made the first
  time a message is listened to, kept with the attempt and deleted with it. It is only played when its
  transcript says the message word for word; otherwise, and whenever the service fails, the browser
  reads the message as before. New web service `mod_criticalcoach_get_speech`.
- The older OpenAI text-to-speech models are not used: OpenAI shuts them down on 6 January 2027.

## 0.2.3 (2026121003), alpha

- Spanish and Brazilian Portuguese are now shipped in `lang/es` and `lang/pt_br`, so the interface is
  translated as soon as the plugin is installed. Before, they were kept apart and Moodle did not load them.

## 0.2.2 (2026121002), alpha

- Reading aloud uses the most natural voice the browser has for the language (for example the
  "Natural" voices of Edge or the Google voices of Chrome) instead of the first one found, and reads
  sentence by sentence so that long messages are not cut off.
- The report lists every attempt of a participant, not only the last one, so earlier conversations and
  grade proposals waiting for review are no longer hidden by a new attempt.

## 0.2.1 (2026121001), alpha

Security and privacy review against the OWASP Top 10:2025 and Moodle's security guidelines.

- New events: conversation of a participant viewed, work file downloaded by somebody other than its
  author, report viewed and grade published.
- The address of an OpenAI-compatible service must use https.
- The privacy metadata declares every stored field about a participant or a tutor.
- Data retention and the security controls are documented (`README.md`, `docs/security.md`).

## 0.2.0 (2026121000), alpha

- The teacher can choose the AI model of each activity among the models the administrator offers for
  the provider of the site (new site settings "models teachers can choose").
- Help text for every setting of the activity form.

## 0.1.0 (2026120900), alpha

First version.

- Activity with coach instructions, blocks of critical questions, question order by importance or by the
  teacher, and a maximum number of questions.
- Knowledge base per activity (PDF, DOCX, TXT, MD and an optional rubric), indexed in the background,
  with semantic retrieval when an embeddings provider is configured and lexical retrieval otherwise.
- Conversation run by the server: one question per turn, at most one follow-up, a required decision
  (accept, adapt, reject with a reason, leave unresolved), a short reaction and a closing summary.
- Fixed rules for the AI and checks on its output: no rewriting, no proposed wording, no talk about
  grades, only the documents and the work as sources.
- Work pasted, uploaded or imported from an assignment.
- Dictation and reading aloud with the browser's speech services; optional avatar.
- Grading: none, by completion, manual, automatic by AI, and AI with tutor review; history of changes;
  notification to tutors; retries of failed AI gradings.
- Report for tutors with transcripts, work and decisions; separate groups respected.
- Custom completion rule, events, Privacy API, backup and restore.
- AI providers: OpenAI-compatible, Anthropic and Google Gemini.
- English strings; Spanish and Brazilian Portuguese in `langpacks/`.

## Pending for version 2

- Server-side voice (speech-to-text and text-to-speech providers) for browsers without speech
  recognition and for consistent voices. `amd/src/voice.js` is the only module to replace.
- A decision on bundling a PDF library to read more PDF files (see `docs/reuse-analysis.md`), and OCR
  for scanned documents.
- A shared library for the provider and retrieval layers used by several plugins.
- An optional `core_ai` backend for sites that manage providers in Moodle's AI subsystem.
- Import of the work from activities other than assignments (the `work_source` interface is ready).
- Advanced grading methods (rubrics and marking guides of Moodle) for the manual grade.
- Streaming of the coach's answers.
- Per-activity choice of provider and model.
- A page with token usage per activity and per course.
- Activity overview integration (Moodle 5.0 and later) and mobile app support.
- Download of the report and of transcripts.
