# Database ER diagram

All tables use InnoDB, utf8mb4 and BIGINT UNSIGNED ids. Arrows read "one to many".

```mermaid
erDiagram
    users ||--o{ campaigns : "created_by"
    users ||--o{ audit_logs : "user_id"
    users ||--o{ contact_imports : "user_id"
    users ||--o{ segments : "created_by"

    contacts ||--o{ contact_group_members : ""
    contact_groups ||--o{ contact_group_members : ""
    contacts ||--o{ contact_tag_map : ""
    tags ||--o{ contact_tag_map : ""
    contacts ||--o{ contact_custom_values : ""
    custom_fields ||--o{ contact_custom_values : ""
    contacts ||--o{ contact_consents : "auditable history"
    contacts ||--o{ campaign_recipients : ""
    contacts ||--o{ messages : ""
    contacts ||--o{ conversations : ""

    whatsapp_accounts ||--|| whatsapp_credentials : "encrypted token"
    whatsapp_accounts ||--o{ whatsapp_templates : ""
    whatsapp_accounts ||--o{ campaigns : ""
    whatsapp_accounts ||--o{ conversations : ""

    whatsapp_templates ||--o{ campaigns : "template_id"
    campaigns ||--o{ campaign_segments : "segment JSON snapshot"
    campaigns ||--o{ campaign_recipients : "audience snapshot"
    campaigns ||--o{ campaign_batches : ""
    campaigns ||--o{ messages : ""
    campaign_recipients ||--o| messages : "message_id"
    messages ||--o{ message_events : ""

    conversations ||--o{ conversation_messages : ""

    contacts {
        bigint id PK
        varchar phone_e164 UK "normalized +E.164"
        varchar name
        varchar email
        varchar company
        varchar industry
        varchar product_interest
        varchar city
        varchar state
        char country "ISO-3166 alpha-2"
        varchar source
        enum status "active|invalid|archived"
        enum consent_status "denormalized: unknown|opted_in|opted_out"
        timestamp last_interaction_at
        timestamps created_updated
    }
    contact_consents {
        bigint id PK
        bigint contact_id FK
        enum consent_status "opted_in|opted_out"
        varchar consent_source
        text consent_text
        varchar evidence_reference
        timestamp captured_at
        timestamp revoked_at
    }
    suppression_list {
        bigint id PK
        varchar phone_e164 UK
        varchar reason
        varchar source
        timestamp suppressed_at
    }
    contact_groups {
        bigint id PK
        varchar name UK
        text description
    }
    contact_group_members {
        bigint id PK
        bigint group_id FK
        bigint contact_id FK
        timestamp created_at
    }
    tags {
        bigint id PK
        varchar name UK
        varchar color
    }
    custom_fields {
        bigint id PK
        varchar field_key UK
        varchar field_label
        enum field_type "text|number|date|boolean|select"
    }
    contact_custom_values {
        bigint id PK
        bigint contact_id FK
        bigint custom_field_id FK
        text value
    }
    segments {
        bigint id PK
        varchar name
        json definition_json "AND/OR rule tree"
        int last_count
    }
    contact_imports {
        bigint id PK
        varchar status
        json mapping_json
        int total_rows
        int processed_rows
        int checkpoint_row "resume point"
    }
    whatsapp_accounts {
        bigint id PK
        varchar waba_id
        varchar phone_number_id UK
        varchar display_phone
        varchar connection_status
        varchar health_status
        varchar messaging_limit "250|2000|10000|100000|UNLIMITED"
        smallint throughput_mps
    }
    whatsapp_credentials {
        bigint id PK
        bigint whatsapp_account_id FK
        text encrypted_access_token
        timestamp token_expires_at
    }
    whatsapp_templates {
        bigint id PK
        bigint whatsapp_account_id FK
        varchar meta_template_id
        varchar name
        varchar language
        varchar category
        varchar status
        json components_json
        varchar quality_status
    }
    campaigns {
        bigint id PK
        varchar name
        bigint template_id FK
        bigint whatsapp_account_id FK
        varchar status "DRAFT ... CANCELLED"
        json variable_mapping_json
        varchar launch_idempotency_key UK
        int count_sent_delivered_read_failed "rollups"
    }
    campaign_segments {
        bigint id PK
        bigint campaign_id FK
        json segment_definition_json
    }
    campaign_recipients {
        bigint id PK
        bigint campaign_id FK
        bigint contact_id FK
        varchar phone_e164
        varchar status
        tinyint attempts
        bigint batch_id FK
        bigint message_id FK
    }
    campaign_batches {
        bigint id PK
        bigint campaign_id FK
        int batch_number
        int recipient_count
        int processed_count
        varchar status
    }
    messages {
        bigint id PK
        bigint campaign_id FK
        bigint contact_id FK
        varchar whatsapp_message_id UK
        varchar status
        timestamp sent_delivered_read_failed_at
    }
    message_events {
        bigint id PK
        bigint message_id FK
        varchar event_type
        timestamp event_timestamp
        json payload_json
    }
    whatsapp_webhook_events {
        bigint id PK
        char event_hash UK "sha256 of raw body"
        varchar event_type
        json payload_json
        varchar processing_status
    }
    conversations {
        bigint id PK
        bigint contact_id FK
        bigint whatsapp_account_id FK
        varchar status
        timestamp last_message_at
    }
    conversation_messages {
        bigint id PK
        bigint conversation_id FK
        varchar direction
        varchar message_type
        text content
        varchar whatsapp_message_id UK
    }
    audit_logs {
        bigint id PK
        bigint user_id FK
        varchar action
        varchar entity
        bigint entity_id
        json metadata
    }
    system_logs {
        bigint id PK
        varchar level
        varchar event
        json context_json
    }
```

## Delete rules

| Parent | Child | On delete |
|---|---|---|
| contacts | group members, tag map, custom values, consents | CASCADE (contacts are archived in normal use; a hard delete is admin-only) |
| contacts | campaign_recipients, messages, conversations | RESTRICT. Campaign history is never silently lost. |
| campaigns | segments, recipients, batches | CASCADE (only DRAFT campaigns can be deleted, enforced by policy) |
| campaigns | messages | SET NULL |
| whatsapp_accounts | credentials | CASCADE |
| whatsapp_accounts | templates, campaigns, conversations | RESTRICT |
| whatsapp_templates | campaigns | RESTRICT |
| messages | message_events | CASCADE |
| users | audit_logs | SET NULL (audit rows outlive users) |

## Additions to the specification and why

- `contacts.industry`, `contacts.product_interest`, `contacts.last_interaction_at` and `contacts.consent_status` (denormalized). The segmentation filters in spec section 8 need these. The consent flag is kept in step with `contact_consents` by the consent service, so 100k-row segment counts don't need a join.
- `segments` and `contact_imports` (saved segments and resumable import tracking are required by spec sections 7 and 8).
- `whatsapp_accounts.messaging_limit`, `quality_rating`, `throughput_mps` and `is_coexistence` (needed to "respect actual Meta limits").
- `campaigns.variable_mapping_json`, `media_json`, `launch_idempotency_key`, `audience_snapshot_at` and counter columns (the wizard, idempotent launch and fast reports).
- `campaign_recipients.batch_id`, `message_id` and `skip_reason` (traceability for excluded recipients).
