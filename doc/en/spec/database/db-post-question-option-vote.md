# Table post-question-option-vote

larpnet: local per-user record of a cast poll vote. Local votes only -- remote-origin poll tallies are still mirrored into post-question-option.replies via the existing ActivityPub inbound path, which does not use this table

## Fields

| Field   | Description                                             | Type               | Null | Key | Default             | Extra |
| ------- | ------------------------------------------------------- | ------------------ | ---- | --- | ------------------- | ----- |
| uri-id  | Id of the item-uri table entry for the poll's root post | int unsigned       | NO   | PRI | NULL                |       |
| uid     | The voting local user                                   | mediumint unsigned | NO   | PRI | NULL                |       |
| option  | post-question-option.id chosen                          | int unsigned       | NO   | PRI | NULL                |       |
| created | When the vote was cast                                  | datetime           | NO   |     | 0001-01-01 00:00:00 |       |

## Indexes

| Name    | Fields              |
| ------- | ------------------- |
| PRIMARY | uri-id, uid, option |
| uid     | uid                 |

## Foreign keys

| Field | Target Table | Target Field |
|-------|--------------|--------------|
| uri-id | [item-uri](help/spec/database/db-item-uri) | id |
| uid | [user](help/spec/database/db-user) | uid |

Return to [database documentation](help/spec/database/index)
