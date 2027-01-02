# Changelog

Changes to `semitexa/assistant` that a consuming application can notice. Sections are
`## <version> — <date>` (newest first); `## Unreleased` collects changes until the
next release tag. This file is machine-read by `update:changelog` and the OS
"What's new" surface — keep entries short and operator-facing.

It begins with 2026.12.30.0435; what earlier releases changed is in their tags and pull requests.

## Unreleased

### Changed
- A model that takes the skills as tools (Gemini, ChatGPT, Claude) names, before it words an answer, what was asked about the site and no skill read: the field `not_read` of `final_answer`, `PlannerResponse::$notRead`. Gemini 2.5 Flash said of such things that there were none in 3 answers of 54 before and in 2 of 148 with it; the others were not measured.

## 2027.01.02.1823 — 2027-01-02

### Added
- A persona (`#[AsAiPersona]`) can have services: `PersonaRegistry::inContainer($container)` makes personas by the container, with their `#[InjectAsReadonly]` properties. So what a project puts in place of a service of the framework, its own guidance for prompts for one, reaches what the model is told. `new PersonaRegistry()` makes them bare, as before. Only the persona that is asked for is made. The terminal's `ai` uses the container.

### Changed
- The summary of a long conversation leaves out which role or rights the person has and what the assistant did not know or could not find, and writes what was read from the system as it was then. Kept there, "the role is unknown" was told to the assistant with every later message.

## 2026.12.30.0435 — 2026-12-30

### Fixed
- The assistant can give null for a tool's input that is required and may be null (`"type": ["integer", "null"]`). It was told of an integer only, and a call without the input was refused as incomplete. An input that may be left out is described as before.
