# Spec format

`SPEC.md` uses the following sections in order. Keep identifiers and paths verbatim. Use concise, unambiguous statements.

- `§G`: goal.
- `§C`: constraints.
- `§I`: named interfaces, written as `I.name`.
- `§V`: numbered invariants, written as `V1`, `V2`, and so on. Never reuse an identifier.
- `§T`: ordered tasks in a Markdown pipe table with columns `id`, `status`, `task`, and `cites`. Cite applicable invariants and interfaces by identifier. Status is `.` for pending, `~` for in progress, or `x` for verified complete.
- `§B`: bug history in a Markdown pipe table with columns `id`, `date`, `cause`, and `fix`. Use `B1`, `B2`, and so on. Never reuse an identifier.

Only the spec skill changes the spec, except that the build skill updates task status. Follow current user and repository instructions when a skill's workflow conflicts with them.
