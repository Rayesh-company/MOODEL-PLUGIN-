# Rayesh Moodle Platform

Rayesh turns authorized Moodle course material into reviewed educational artifacts and native learning experiences while Moodle remains the academic authority.

## Language

**Learning Package**:
A teacher-facing course workspace that groups learning objectives, selected sources, generated artifacts, and publication links.
_Avoid_: Project, course section, student package

**Source Reference**:
An authorized locator for actual Moodle course material in its applicable context.
_Avoid_: File ID, uploaded input

**Source Revision**:
An immutable identity for the exact source content used for processing, including its provenance and coverage.
_Avoid_: Latest source, current file

**Knowledge Segment**:
A derived excerpt anchored to a Source Revision by page, heading, time range, or another stable location.
_Avoid_: Chunk, context blob

**Generation Job**:
A durable request to produce one educational outcome from a fixed source and configuration snapshot.
_Avoid_: Request, workflow run

**Attempt**:
One fenced execution of a Generation Job. A retry or resumed producer receives a new Attempt identity.
_Avoid_: Try, retry count

**Artifact**:
A generated educational object such as a transcript, assessment, glossary, slide deck, or project prompt.
_Avoid_: AI output, content item

**Artifact Revision**:
An immutable version of an Artifact. Editing or regeneration creates another revision.
_Avoid_: Draft version, latest output

**Approval**:
An authorized human decision accepting one exact Artifact Revision.
_Avoid_: Publish approval, general approval

**Release Authorization**:
Authority to publish an approved Artifact Revision to a specified destination, audience, and settings.
_Avoid_: Approval, publish flag

**Publication**:
The durable relationship between an approved Artifact Revision, its release configuration, and the resulting native Moodle identity.
_Avoid_: Export, generated activity

**Assistant Instance**:
A course activity with an access context, approved-source policy, tutor configuration, and retention settings.
_Avoid_: Chatbot, global assistant

**Conversation**:
A user-owned message history scoped to one Assistant Instance.
_Avoid_: Chat session, transcript
