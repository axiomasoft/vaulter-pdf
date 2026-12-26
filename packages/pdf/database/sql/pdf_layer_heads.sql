CREATE TABLE v_pdf_layer_heads (
    tenant_id varchar(64) NOT NULL,
    workspace_id varchar(191) NOT NULL,
    resource_id varchar(191) NOT NULL,
    original_revision_id varchar(191) NOT NULL,
    layer_id varchar(191) NOT NULL,
    head_version bigint NOT NULL DEFAULT 0 CHECK (head_version >= 0),
    generation bigint NOT NULL DEFAULT 0 CHECK (generation >= 0),
    last_event_seq bigint NOT NULL DEFAULT 0 CHECK (last_event_seq >= 0),
    original_sha256 char(64) NOT NULL CHECK (original_sha256 ~ '^[0-9a-f]{64}$'),
    snapshot_json jsonb NOT NULL DEFAULT '{"marks":{},"fields":{}}',
    created_at timestamptz NOT NULL DEFAULT now(),
    updated_at timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (tenant_id, workspace_id, resource_id, original_revision_id),
    UNIQUE (tenant_id, workspace_id, resource_id, original_revision_id, layer_id)
);
CREATE INDEX v_pdf_layer_heads_resource_idx ON v_pdf_layer_heads (tenant_id, resource_id);
