CREATE TABLE v_pdf_layer_revisions (
    id uuid PRIMARY KEY DEFAULT uuidv7(),
    tenant_id varchar(64) NOT NULL,
    workspace_id varchar(191) NOT NULL,
    resource_id varchar(191) NOT NULL,
    original_revision_id varchar(191) NOT NULL,
    layer_id varchar(191) NOT NULL,
    revision_version bigint NOT NULL CHECK (revision_version >= 1),
    parent_version bigint CHECK (parent_version IS NULL OR parent_version >= 1),
    event_seq bigint NOT NULL CHECK (event_seq >= 1),
    event_id varchar(191) NOT NULL,
    fingerprint char(64) NOT NULL CHECK (fingerprint ~ '^[0-9a-f]{64}$'),
    mark_id varchar(191) NOT NULL,
    expected_mark_version bigint NOT NULL DEFAULT 0 CHECK (expected_mark_version >= 0),
    kind varchar(32) NOT NULL CHECK (kind IN ('highlight','underline','note','reply','form')),
    page integer NOT NULL CHECK (page >= 1),
    rect_pt jsonb NOT NULL,
    body text NOT NULL DEFAULT '',
    parent_id varchar(191),
    is_internal boolean NOT NULL DEFAULT false,
    author_id varchar(64) NOT NULL,
    created_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (tenant_id, workspace_id, resource_id, original_revision_id, revision_version),
    UNIQUE (tenant_id, workspace_id, event_id),
    FOREIGN KEY (tenant_id, workspace_id, resource_id, original_revision_id, layer_id)
        REFERENCES v_pdf_layer_heads (tenant_id, workspace_id, resource_id, original_revision_id, layer_id)
        ON DELETE RESTRICT
);
CREATE INDEX v_pdf_layer_rev_head_fk_idx ON v_pdf_layer_revisions (tenant_id, workspace_id, resource_id, original_revision_id, layer_id);
CREATE INDEX v_pdf_layer_rev_page_idx ON v_pdf_layer_revisions (tenant_id, workspace_id, resource_id, original_revision_id, page);
CREATE INDEX v_pdf_layer_rev_mark_idx ON v_pdf_layer_revisions (tenant_id, workspace_id, mark_id);
