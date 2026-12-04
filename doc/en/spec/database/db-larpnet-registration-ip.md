# Table larpnet-registration-ip

larpnet: recent registration attempts per IP (HMAC, never the raw address), for rate limits and the risk score; rows older than a week are purged

## Fields

| Field   | Description           | Type         | Null | Key | Default             | Extra          |
| ------- | --------------------- | ------------ | ---- | --- | ------------------- | -------------- |
| id      |                       | int unsigned | NO   | PRI | NULL                | auto_increment |
| ip-hash | HMAC of the client IP | varchar(64)  | NO   |     |                     |                |
| created |                       | datetime     | NO   |     | 0001-01-01 00:00:00 |                |

## Indexes

| Name    | Fields           |
| ------- | ---------------- |
| PRIMARY | id               |
| ip-hash | ip-hash, created |
| created | created          |


Return to [database documentation](help/spec/database/index)
