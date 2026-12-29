CREATE TABLE v_pdf_layer_merge_operations (
    id uuid PRIMARY KEY DEFAULT uuidv7(),
    tenant_id varchar(64) NOT NULL,
    workspace_id varchar(191) NOT NULL,
    resource_id varchar(191) NOT NULL,
    original_revision_id varchar(191) NOT NULL,
    layer_id varchar(191) NOT NULL,
    subject_id varchar(64) NOT NULL,
    operation_id varchar(191) NOT NULL,
    fingerprint char(64) NOT NULL CHECK (fingerprint ~ '^[0-9a-f]{64}$'),
    layer_revision bigint NOT NULL CHECK (layer_revision >= 1),
    generation bigint NOT NULL CHECK (generation >= 1),
    acked_seq bigint NOT NULL DEFAULT 0 CHECK (acked_seq >= 0),
    original_sha256 char(64) NOT NULL CHECK (original_sha256 ~ '^[0-9a-f]{64}$'),
    snapshot_json jsonb NOT NULL,
    receipt_json jsonb NOT NULL,
    created_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (tenant_id, workspace_id, subject_id, resource_id, operation_id),
    FOREIGN KEY (tenant_id, workspace_id, resource_id, original_revision_id, layer_id)
        REFERENCES v_pdf_layer_heads (tenant_id, workspace_id, resource_id, original_revision_id, layer_id)
        ON DELETE RESTRICT
);
CREATE INDEX v_pdf_layer_merge_head_fk_idx ON v_pdf_layer_merge_operations (tenant_id, workspace_id, resource_id, original_revision_id, layer_id);
CREATE INDEX v_pdf_layer_merge_scope_ver_idx ON v_pdf_layer_merge_operations (tenant_id, workspace_id, resource_id, original_revision_id, layer_revision);
