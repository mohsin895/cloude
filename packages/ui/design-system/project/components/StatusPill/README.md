# StatusPill

Shows a lifecycle state from the Phase 00 architecture (service, order, invoice, domain) with a fixed tone and label.

- States are text plus colour, never colour alone. Live states (`active`, `provisioning`) pulse gently; the pulse stops under reduced motion.
- Map backend enum values directly to `status`; do not invent new labels in screens.
