# Changelog

Changes to `semitexa/assistant` that a consuming application can notice. Sections are
`## <version> — <date>` (newest first); `## Unreleased` collects changes until the
next release tag. This file is machine-read by `update:changelog` and the OS
"What's new" surface — keep entries short and operator-facing.

It begins with 2026.12.30.0435; what earlier releases changed is in their tags and pull requests.

## 2026.12.30.0435 — 2026-12-30

### Fixed
- The assistant can give null for a tool's input that is required and may be null (`"type": ["integer", "null"]`). It was told of an integer only, and a call without the input was refused as incomplete. An input that may be left out is described as before.
