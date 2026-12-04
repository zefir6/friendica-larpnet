# Table larpnet-matrix-escrow

larpnet: per-user chat (Matrix) encryption mode, plus the server-held recovery passphrase in Standard mode -- see addon/larpnet_matrix/CLAUDE.md 'Encryption modes'

## Fields

| Field          | Description                                                                                   | Type               | Null | Key | Default             | Extra |
| -------------- | --------------------------------------------------------------------------------------------- | ------------------ | ---- | --- | ------------------- | ----- |
| uid            | Owner User id                                                                                 | mediumint unsigned | NO   | PRI | NULL                |       |
| mode           | standard (server holds the recovery passphrase) or private (only the user does)               | varchar(16)        | NO   |     | standard            |       |
| state          | pending (passphrase issued, no client has applied it to the account yet) or active            | varchar(16)        | NO   |     | pending             |       |
| passphrase-enc | Recovery passphrase, secretbox-encrypted with LARPNET_MATRIX_ESCROW_KEY; NULL in private mode | text               | YES  |     | NULL                |       |
| updated        | Last change                                                                                   | datetime           | NO   |     | 0001-01-01 00:00:00 |       |

## Indexes

| Name    | Fields |
| ------- | ------ |
| PRIMARY | uid    |

## Foreign keys

| Field | Target Table | Target Field |
|-------|--------------|--------------|
| uid | [user](help/spec/database/db-user) | uid |

Return to [database documentation](help/spec/database/index)
