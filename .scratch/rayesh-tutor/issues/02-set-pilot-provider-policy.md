# Set the pilot's model data and provider policy

Type: grilling
Label: `wayfinder:grilling`
Status: closed
Assignee: Codex

## Question

Which environment may make a real generation call, who can approve that route, and what approved transcript content, student question text, and request metadata may leave Moodle? Define allowed retention and logging for the processor and provider, what data the pilot can use, and what happens when no approved route is configured. The outcome should let a later qualification ticket evaluate a real route without guessing at institutional policy.

## Resolution

The local Moodle pilot may demonstrate a real model call using a synthetic Persian transcript and question. Keep the deterministic provider for repeatable fixture tests. For the live demo, use one configured and validated route. Send the synthetic question, selected evidence, and an opaque request ID, with the instructions needed to generate the answer. Keep personal identifiers out of the model payload and transcript text, question text, and answer text out of processor and Moodle application logs.

The deployment owner must approve the purpose, provider region, permitted data classes, and verified retention terms before sending real course material or student questions. Approval to publish a transcript in Moodle does not authorize provider processing. Follow the [existing local acceptance policy](../../rayesh-delivery/local-acceptance.md) for deployment approval.

When the configured route is unavailable, show that Generated Explain is unavailable. Find References remains accessible under its existing Moodle access checks.
