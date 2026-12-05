# Ripe 1.3.14 — template drafts and backup reporting

The template editor previews submitted content in a separate tab using existing
content validation, sanitisation and synthetic substitutions. Saving stays in
the editor. A unique new name creates a separate template. Publication is a
separate action from saving and delivery.

Migration `20261206000000` copies referenced revision rows byte-for-byte into
campaign revision storage and redirects both campaign foreign keys before
pruning. The migration retains the current draft and separately published
revision. Campaign records, approval snapshots, delivery history and test
revisions keep their existing values. Campaign selections made after the
migration retain the same exact bytes inside the campaign write transaction.
The current retention policies impose no separate deadline for superseded
reusable template rows. Referenced content stays in the campaign backup set.

The operations scheduler processes a due backup before Doctor. Doctor gives
successful daily work a bounded completion allowance, checks that the files
still exist and reports an unsuccessful scheduled backup. The existing
destination adapter describes a filesystem copy. Off-server custody depends
on the host’s actual backing mount.

Build the reviewed clean source with `tools/release/build-1.3.14-runtime.sh`
and the original signing identity. The native update accepts signed Ripe
1.3.13 with schema 20261025000000. The updated schema is 20261206000000.
Use the published source package and original sidecars to verify the complete
installed inventory before starting an operation. The old executable cannot
use the new schema. Roll back through the verified complete native recovery
checkpoint and encrypted safety backup.

Deploy to Hatha Yoga Space Emailer first. Confirm versions and schema, compare
campaign and snapshot state, verify readiness and the actual worker and
scheduler heartbeats. After Hatha passes, repeat for Unbubble Emailer. Leave
unrelated services and operator delivery intent alone. Preserve the
installation-specific update and recovery receipts for both hosts.
