# Decisions

Choices made where the specification left room, each with the simplest option that met it.

## Architecture

1. **Own provider layer instead of `core_ai`.** Moodle's AI subsystem has no embeddings, no separate
   system prompt and no JSON mode. The provider layer of the existing plugins was adapted. Reasons and
   the way back to `core_ai` are in `reuse-analysis.md`.
2. **Three providers, chosen site-wide:** OpenAI (or any service that speaks its API, through the base
   URL), Anthropic and Google Gemini. No provider was created that did not already exist in the other
   plugins. Keys are stored with Moodle's encrypted setting type and never appear in code or logs.
3. **Embeddings are optional.** With an OpenAI or Gemini key, fragments get vectors and retrieval is
   cosine similarity plus a lexical score. Without one (for example a site that only uses Anthropic),
   retrieval matches words. The plugin works either way and says which mode applies in its settings.
4. **PDF, DOCX, TXT and MD are read in PHP, with no library.** The PDF reader handles text PDFs; a file
   without readable text is named in the indexing status instead of failing silently. Bundling a PDF
   library is an open question for the owner (`reuse-analysis.md`).
5. **No Composer dependency, no build step beyond Moodle's own `grunt`.**

## Conversation

6. **The server decides the flow.** Which block each question uses, how many are left, whether a follow-up
   is allowed and when the conversation closes are computed in PHP. The model only writes text. The limit
   of questions and "one follow-up per question" therefore cannot be talked around.
7. **Question order "by importance":** one extra AI call at the start ranks the blocks for this work. If
   its answer cannot be used, the teacher's order applies. With more blocks than questions the lowest
   ranked are left out; with fewer, the plan goes round the blocks again and the model is told to go
   deeper into a different aspect.
8. **A follow-up is the model's choice, within the limit.** After the first answer the model may ask one
   follow-up or none. After the follow-up answer the decision is requested without calling the model.
9. **The request for a decision is a fixed text,** not written by the AI, and the four options are
   buttons. Rejecting needs a reason, checked in the browser and again on the server.
10. **The note "what I will change":** the participant may write it. If left empty, the model summarises
    it from the participant's own answers, in one sentence, and the report marks it as "summarised by the
    coach".
11. **The reaction and the next question come from one AI call,** to halve cost and waiting time. They
    are stored as two messages.
12. **The closing summary is assembled by the server** from the stored decisions (focus → decision →
    planned change, unresolved ones listed apart), followed by the teacher's closing message. It is not
    written by the AI, so it always has the same shape and cannot contain a rewrite.
13. **Checks on what the model writes.** Every text shown to the participant goes through `output_guard`:
    phrases that introduce proposed wording or talk about grades (English, Spanish, Portuguese) and long
    quotations that are not in the work. A question that fails is requested once more with a reminder;
    if it fails again, a fixed neutral question about the block is used. A follow-up, reaction or note
    that fails is dropped. This is a second line of defence, not a guarantee; see `ai-behaviour.md`.
14. **A failed AI call changes nothing.** The model is called before anything is written, so the chat
    shows a message with "Try again" and the same call is repeated. Answers already sent are kept.
15. **Language.** Fixed language: the model is told to write in it and the fixed texts of the chat use
    that language pack. Participant's language: the model follows the participant, and the fixed texts
    use the participant's Moodle language.
16. **The work is text.** An uploaded file is converted to text once, when the attempt starts; the file is
    kept for the tutor. Work longer than the site limit (default 40,000 characters) is cut in the prompts.
17. **Importing from another activity** is implemented for assignments (latest submission: online text
    and readable files) behind the `work_source` interface. The participant confirms with a button; if
    there is no submission the normal form is shown.
18. **Attempts.** "One" or "unlimited". A new attempt can start only when the previous one is finished.
    An attempt left half-way can be resumed at any time.

## Voice and avatar

19. **Browser speech only** (`SpeechRecognition`, `speechSynthesis`), isolated in `amd/src/voice.js`
    behind `canListen`, `canSpeak`, `createListener`, `speak` and `stopSpeaking`. No paid voice provider.
    Where the browser cannot dictate (Firefox), the microphone button is replaced by a short notice.
20. **Dictation only fills the answer box.** Nothing is sent until the participant presses Send.
21. **Automatic reading is a per-user choice,** stored as the user preference
    `mod_criticalcoach_autoread`, when the teacher allows automatic reading. Messages already on the page
    are not read again on reload.
22. **Avatar:** with one image it is used for both states. With `prefers-reduced-motion` the image at rest
    is always shown.

## Grading

23. **Five configurations:** no grade; by completion (highest grade on closing); manual by the tutor;
    automatic by AI; AI with tutor review (default when a grade is set).
24. **The AI grades from 0 to 100** and the plugin converts to points or to the scale. Only a JSON answer
    with a number in range is accepted.
25. **Nothing is written to the gradebook until a grade is approved.** A proposal lives only in the
    plugin's table, so neither the gradebook nor the participant can see it. The participant's page says
    only that the grade will appear when published.
26. **Retries:** a failed AI grading is tried again by a scheduled task every ten minutes, at most three
    times in total; then the attempt goes to manual grading and the tutors are notified.
27. **With several attempts the gradebook gets the best published grade.**
28. **History:** every approval or change stores who, when, the AI grade, the previous grade and the new
    one. Rows are never edited.
29. **Tutors are notified** (message provider `gradereview`) when a proposal is ready or an attempt falls
    back to manual. With separate groups, only tutors who share a group with the participant, or who can
    access all groups.

## Data

30. **Fragments are not backed up.** They are rebuilt from the restored documents by the indexing task.
    Vectors depend on the embeddings model of each site.
31. **Deleting a block keeps past decisions:** each decision stores the focus text it was taken on.
32. **Token usage** is added up per attempt (`tokensin`, `tokensout`), including the grading call.
33. **Privacy:** a participant's export contains the published grade only. Deleting a tutor's data keeps
    participants' grades and removes the reference to the tutor.

## Testing

34. **Simulated AI.** `tests/fixtures/fake_chat_provider.php` answers each task with a fixed text of the
    right shape. PHPUnit injects it; a Behat site always uses it, so no test can reach a real provider.
35. **Language packs.** English, Spanish and Brazilian Portuguese are shipped in `lang/`, so the
    interface is translated as soon as the plugin is installed. They were first kept outside `lang/`
    to be sent to AMOS; the owner asked for the translations to work out of the box (version 0.2.3).
36. **Natural voice.** Asked for by the owner after trying the voices of the browser (version 0.2.4).
    The site reads the coach messages with OpenAI, off by default. OpenAI retires its text-to-speech
    models on 6 January 2027, so the audio comes from a conversational audio model (`gpt-audio-1.5`)
    told to read the text. Because such a model could say something else, the transcript it returns is
    compared with the message, ignoring case and punctuation, and audio that differs is discarded. The
    voice always uses the OpenAI key, whatever provider writes the coach turns. Audio is not backed up
    nor exported: it can be made again from the message.

## Not in this version

See "Pending for version 2" in `CHANGES.md`.
