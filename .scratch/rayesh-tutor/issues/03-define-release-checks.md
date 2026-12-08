# Define the checks Moodle applies before answer release

Type: grilling
Label: `wayfinder:grilling`
Status: closed
Assignee: Codex

## Question

What proof must Moodle have before the candidate can be released? Define the bounded evidence bundle for one short approved transcript, how it records every source dependency, which access and assessment checks apply before generation and immediately before release, and how invalid evidence IDs, unsupported claims, conflicting passages, and provider failures are handled. Include the case where a source supplied to the model is revoked even though the candidate never cites it.

## Resolution

1. Before generation, Moodle checks current activity access and protected assessment state. Verify the approved Publication, Source Revision, and Knowledge Segments before sending evidence. For the pilot, send the whole approved transcript only when it fits the configured budget. Preserve the segment anchors and record every segment and exact revision sent in a request manifest. If the transcript exceeds the budget, the pilot must give an explicit unavailable outcome with a course-material coverage explanation backed by Moodle. Lecture-scale context selection is outside this map.
2. Buffer the complete candidate. Validate its schema and ensure every evidence ID belongs to the verified request evidence. Check that the passages support each substantive course claim. A valid ID alone cannot establish support. Moodle derives citation titles, timestamps, and links from its authorized records.
3. Before release, Moodle rechecks activity access, the assistant's current teaching mode and source scope, protected assessment state, and the complete input manifest. Discard the whole candidate if any input is no longer authorized, even if it goes uncited. Use a fresh student request for any retry.
4. Report a protected outcome when Moodle blocks assistance. Clarify ambiguity and abstain when the evidence is insufficient. When approved passages conflict, cite both only if describing the disagreement answers the question. Otherwise abstain. A provider failure or invalid candidate gives an unavailable outcome. Failed release exposes none of the candidate prose, citations, or source excerpts.
