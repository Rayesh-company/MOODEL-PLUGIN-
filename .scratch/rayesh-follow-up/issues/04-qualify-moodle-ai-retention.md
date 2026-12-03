# Qualify Moodle AI action data retention

Status: ready-for-agent

## What to build

Determine whether Rayesh can enable Moodle's native AI route while meeting the product's data retention and provider policies. Moodle 5.3.1 core AI records prompt text, generated content and provider error details during its normal action lifecycle.

## Acceptance criteria

- [ ] Reproduce persistence and native provider selection against the pinned Moodle version with synthetic marker text.
- [ ] Qualify a supported native configuration or action integration that records only permitted fields and enforces the selected provider.
- [ ] Verify normal and failed dispatch, retention and deletion against real Moodle storage and record the deployment policy decision.
