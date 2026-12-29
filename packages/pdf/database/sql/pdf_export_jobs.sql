CREATE TABLE v_pdf_export_jobs (
    id uuid PRIMARY KEY DEFAULT uuidv7(),
    tenant_id varchar(64) NOT NULL,
    workspace_id varchar(191) NOT NULL,
    resource_id varchar(191) NOT NULL,
    original_revision_id varchar(191) NOT NULL,
    original_sha256 char(64) NOT NULL CHECK (original_sha256 ~ '^[0-9a-f]{64}$'),
    subject_id varchar(64) NOT NULL,
    operation_id varchar(191) NOT NULL,
    fingerprint char(64) NOT NULL CHECK (fingerprint ~ '^[0-9a-f]{64}$'),
    state varchar(32) NOT NULL CHECK (state IN ('queued','running','succeeded','failed')),
    options_json jsonb NOT NULL,
    output_blob_id uuid REFERENCES v_blobs(id) ON DELETE RESTRICT,
    output_sha256 char(64) CHECK (output_sha256 IS NULL OR output_sha256 ~ '^[0-9a-f]{64}$'),
    signature_status varchar(64) NOT NULL DEFAULT 'none',
    warnings_json jsonb NOT NULL DEFAULT '[]',
    report_json jsonb NOT NULL DEFAULT '{}',
    error_code varchar(128),
    created_at timestamptz NOT NULL DEFAULT now(),
    finished_at timestamptz,
    UNIQUE (tenant_id, workspace_id, subject_id, resource_id, operation_id),
    CHECK (state <> 'succeeded' OR output_blob_id IS NOT NULL)
);
CREATE INDEX v_pdf_export_jobs_output_blob_fk_idx ON v_pdf_export_jobs (output_blob_id);
CREATE INDEX v_pdf_export_jobs_scope_idx ON v_pdf_export_jobs (tenant_id, workspace_id, resource_id, created_at DESC);
