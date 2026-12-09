# Reuse analysis

What `mod_criticalcoach` takes from the existing RSMAX Consulting plugins, what it does not, and why.
The five plugins were read; none of them was modified.

## Summary

| Need | Decision | Source |
| --- | --- | --- |
| Chat providers (OpenAI-compatible, Anthropic, Gemini) | Adapted | `mod_airoleplay`, `mod_ailivesession` |
| Retries, timeouts, rate limit per user and per site | Adapted | `mod_airoleplay` |
| Neutralising delimiters in user text before it reaches a prompt | Adapted | `mod_airoleplay` |
| Fake AI provider for tests, selected by the factory | Pattern adapted | `mod_ailivesession` |
| Fragmenting documents, embeddings, vector storage, hybrid retrieval | Adapted | `block_openaiagent` |
| Reading a participant's submission from `mod_assign` | Adapted | `local_rsmaxtutor` |
| DOCX text extraction with `ZipArchive` | Adapted | `local_rsmaxtutor` |
| Browser dictation and reading aloud, avatar at rest / talking | Idea reused, code rewritten | `mod_airoleplay` |
| Grade proposed by the AI and released by a tutor | Idea reused, code rewritten | `mod_airoleplay`, `mod_ailivesession` |
| CI matrix and development containers | Pattern reused | `mod_ailivesession` |
| PDF text extraction without a library | Adapted and extended | `block_openaiagent` (its own fallback reader) |
| Conversation engine, decisions, summary, output checks | Written from scratch | (none) |
| Licence checks of the commercial plugins | Not reused, not read | (none) |

Every file with adapted code carries a second copyright line,
`@copyright <year> RSMAX Consulting (portions adapted from <plugin>)`. The list is at the end of this document.

## Plugin by plugin

### AI Roleplay (`mod_airoleplay`)

Reused: the shape of the provider layer. A base class that decrypts the key, caps the answer length,
retries on 429 and 5xx with back-off, limits the calls per user and per site with a cache, and turns
provider errors into one exception type. The three providers (OpenAI-compatible with a configurable base
URL, Anthropic, Gemini) follow the same request and response handling. Also the small function that breaks
runs of delimiter characters in text written by users.

Reused as an idea only: dictation and reading aloud with the speech APIs of the browser; the avatar that
changes image while the AI speaks; a grade that stays "in review" until a tutor releases it. The code of
those parts is new, because here voice is isolated in one AMD module with a four-function interface, the
avatar reacts to two states (writing and speaking) and respects `prefers-reduced-motion`, and the review
flow has its own table and history.

Not reused: it has no knowledge base, no fake provider for tests and no token accounting. Its licence
validation was neither copied nor read.

### AI Live Sessions (`mod_ailivesession`)

Reused: the OpenAI-compatible provider details that AI Roleplay lacks (`max_completion_tokens` with a
fallback to `max_tokens`, JSON answers through `response_format`) and the pattern of a scripted provider in
`tests/fixtures` that the factory returns under Behat and that PHPUnit tests can inject. Its GitHub Actions
matrix and its handling of separate groups in reports were the model for ours.

Not reused: real-time sessions, WebRTC and server voice, which this activity does not need.

### AI Viva (`mod_aiviva`)

Nothing reused. Its AI client only speaks to OpenAI, and it reads PDFs by sending the file to the provider,
with a weak text fallback. That would send the whole knowledge base to a third party on every indexing run
and would tie the plugin to one provider.

### Open Agent (`block_openaiagent`)

The only plugin with retrieval, and the source of the RAG layer here (as suggested during development):
fragments with overlap cut on paragraph boundaries, embeddings from OpenAI or Gemini in batches, vectors
stored as packed 32-bit floats in a text column, retrieval that mixes cosine similarity with a lexical
score, and a lexical-only mode when the site has no embeddings provider.

Changes made: fragments belong to one activity and every query filters by it; the code lives in the
`\mod_criticalcoach\rag` namespace behind small classes (`chunker`, `embedder`, `embeddings`, `indexer`,
`retriever`, `vector_codec`) so it can be lifted out later; and a fragment with no lexical or semantic
relation to the query is dropped rather than returned as "the least bad", because this activity must
recognise that a topic is absent from the documents.

Also adapted: its small PDF text reader in plain PHP, which Open Agent uses when its library is not
available. Here it was extended (object streams, page order, ToUnicode maps per font) because it is the
only reader.

Not reused: Open Agent bundles the Smalot PdfParser library as its main PDF reader. Bundling a third-party
library is an external dependency, which needs approval first. See "Open question" below.

### RSMAX AI Tutor (`local_rsmaxtutor`)

Adapted: how to find the latest submission of a user in an assignment (online text and files) and
reading DOCX as a ZIP of XML. Here the first sits behind the `work_source` interface, so other activity
types can be added. Not reused: its Composer libraries (`smalot/pdfparser`, `phpoffice/phpword`), which
this plugin must not carry. Its rule of accepting a grade only from a JSON
answer, never from free text, was adopted.

## Why not `core_ai`

Moodle's AI subsystem (4.5 to 5.3) offers text generation, summarising, explaining and image generation.
It has no embeddings action, no system prompt separate from the user message, and no control over JSON
answers or token limits per call. The coach depends on a fixed system prompt and on JSON for three of its
five tasks, and retrieval needs embeddings. The provider layer of the existing plugins covers all of it,
so it was adapted. `chat_provider` is an interface: a `core_ai` backend can be added later for sites that
only want text generation with lexical retrieval.

## Proposal: a shared library

The provider layer now exists in three plugins (AI Roleplay, AI Live Sessions, this one) and the RAG
layer in two (Open Agent, this one), each copy slightly different. A shared plugin, for example
`local_aicore`, could own:

- `chat_provider`, `result`, the exception, the three providers, the factory and the rate limit;
- `chunker`, `embedder`, `embeddings`, `vector_codec` and the scoring part of `retriever`;
- the scripted provider for tests.

Each plugin would keep its own tables, prompts and settings pages. It was not done now because it means
changing the original plugins, a new dependency for their existing customers, and a question of ownership:
this plugin belongs to the IDB and must install on its own from the Moodle plugins directory. The classes
here were kept free of activity logic so the extraction is mechanical if it is approved.

## Open question

**PDF reading.** The plain PHP reader handles text PDFs with standard or ToUnicode-mapped fonts, compressed
streams and object streams. It does not handle encrypted PDFs or fonts without a Unicode map, and scanned
PDFs have no text for any library. Files it cannot read are named to the teacher in the indexing status.
Bundling Smalot PdfParser (LGPL, pure PHP, already used in Open Agent) would read more files, at the cost
of a third-party library to declare and keep updated. Decision pending.

## Files with adapted code

| File | Adapted from |
| --- | --- |
| `classes/ai/chat_provider.php` | `mod_airoleplay` |
| `classes/ai/api_exception.php` | `mod_airoleplay` |
| `classes/ai/provider/base.php` | `mod_airoleplay` |
| `classes/ai/provider/openai_compatible.php` | `mod_airoleplay`, `mod_ailivesession` |
| `classes/ai/provider/anthropic.php` | `mod_airoleplay` |
| `classes/ai/provider/gemini.php` | `mod_airoleplay` |
| `classes/ai/factory.php` | `mod_ailivesession` |
| `classes/local/prompt_guard.php` | `mod_airoleplay` |
| `classes/local/worksource/assign_source.php` | `local_rsmaxtutor` |
| `classes/rag/chunker.php` | `block_openaiagent` |
| `classes/rag/embeddings.php` | `block_openaiagent` |
| `classes/rag/extractor.php` | `block_openaiagent`, `local_rsmaxtutor` |
| `classes/rag/pdf_text.php` | `block_openaiagent` |
| `classes/rag/retriever.php` | `block_openaiagent` |
| `classes/rag/vector_codec.php` | `block_openaiagent` |
