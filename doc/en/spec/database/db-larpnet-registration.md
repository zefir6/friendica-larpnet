# Table larpnet-registration

larpnet: a registration waiting for its email address to be confirmed -- see src/Model/LarpnetRegistration.php. The user row exists (verified=0, blocked=1) until confirmation or expiry

## Fields

| Field          | Description                                                           | Type               | Null | Key | Default             | Extra |
| -------------- | --------------------------------------------------------------------- | ------------------ | ---- | --- | ------------------- | ----- |
| uid            | The pending user                                                      | mediumint unsigned | NO   | PRI | NULL                |       |
| public-id      | Opaque id the client confirms the code against                        | varchar(64)        | NO   |     |                     |       |
| token-hash     | sha256 of the emailed link token                                      | varchar(64)        | NO   |     |                     |       |
| code-hash      | HMAC of the emailed 6-digit code                                      | varchar(64)        | NO   |     |                     |       |
| attempts       | Wrong code entries so far                                             | tinyint unsigned   | NO   |     | 0                   |       |
| sends          | Emails sent so far                                                    | tinyint unsigned   | NO   |     | 1                   |       |
| last-sent      | When the last email went out                                          | datetime           | NO   |     | 0001-01-01 00:00:00 |       |
| created        |                                                                       | datetime           | NO   |     | 0001-01-01 00:00:00 |       |
| expires        | Unconfirmed accounts are deleted after this                           | datetime           | NO   |     | 0001-01-01 00:00:00 |       |
| needs-approval | Goes to the admin approval queue once confirmed                       | boolean            | NO   |     | 0                   |       |
| note           | Note to the admin, with the automatic check's findings                | text               | YES  |     | NULL                |       |
| language       |                                                                       | varchar(32)        | NO   |     |                     |       |
| application-id | App that registered (native apps), to hand it a token on confirmation | int unsigned       | YES  |     | NULL                |       |

## Indexes

| Name       | Fields            |
| ---------- | ----------------- |
| PRIMARY    | uid               |
| public-id  | UNIQUE, public-id |
| token-hash | token-hash        |
| expires    | expires           |

## Foreign keys

| Field | Target Table | Target Field |
|-------|--------------|--------------|
| uid | [user](help/spec/database/db-user) | uid |

Return to [database documentation](help/spec/database/index)
