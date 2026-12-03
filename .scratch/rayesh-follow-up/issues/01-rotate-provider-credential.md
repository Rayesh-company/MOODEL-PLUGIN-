# Rotate the previously embedded provider credential

Status: ready-for-human
Owner: University provider credential owner

## What to build

Revoke the credential previously embedded in provider configuration and provision a replacement through the approved secret store. Coordinate the deployment change with university operators and record confirmation without storing credential values.

## Acceptance criteria

- [ ] Check the provider's activity records for use of the old credential in the exposure window.
- [ ] Revoke the old credential and verify the approved installation can authenticate with its replacement.
- [ ] Record the owner's rotation confirmation and any separately approved repository history remediation.

Related delivery ticket [Secure one approved provider route](../../rayesh-delivery/issues/04-secure-provider-route.md).
