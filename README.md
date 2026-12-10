# Semitexa Assistant

The agent layer of Semitexa: a planner that turns what a user asks in prose into calls to the project's tools, with personas, conversation history and execution policies. It talks to models through `semitexa/llm`.

## Install

Included in every project created by the installer (https://semitexa.com/install.sh), through `semitexa/os`. On its own:

```bash
composer require semitexa/assistant
```

It requires `semitexa/llm` (the model providers) and `semitexa/core` (tools and discovery).

## Purpose

A model that is handed a project's tools needs to know which ones it may call, for whom, and which need a person's yes first. This package reads the tools the project declares with `#[AsTool]` (`semitexa/core`), scopes them to the tenant and the surface asking, plans with the configured model, and runs what it planned under each tool's policy.

## Key features

- `Planner`: asks the model what to do next, as a tool call or JSON, and reads the answer into a `PlannerResponse`.
- `SkillRegistry` and `SkillManifest`: the tools a model may see, read from `#[AsTool]` (and the deprecated `#[AsAiSkill]`).
- `TenantSkillScope`: a tenant sees shared tools and its own modules' tools only.
- `SkillExecutor`: runs a planned call under its policy: `AiExecutionKind`, `AiRiskLevel`, `AiConfirmationMode`, `AiArgumentPolicy`.
- Personas with `#[AsAiPersona]`, collected by `PersonaRegistry`.
- `ConversationSession` and `ConversationSummarizer`: history kept within the model's budget.
- Console: `ai` (the interactive assistant), `ai:skills` (the tools a model sees).

## Moved from semitexa/llm

Until 2026.12 these classes lived in `semitexa/llm` under `Semitexa\Llm\...`. They are now `Semitexa\Assistant\...`, at the same path below the namespace. For one release `semitexa/llm` resolves the old names to the new classes when this package is installed; switch your imports to the new names.

Docs: https://semitexa.com/docs/llm/skills
