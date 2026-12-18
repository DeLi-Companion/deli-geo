CREATE TABLE IF NOT EXISTS geo_build_state (
    role text PRIMARY KEY CHECK (role IN ('next', 'current', 'previous')),
    build_id text NOT NULL,
    format_version integer NOT NULL,
    activated_at timestamptz
);

CREATE TABLE IF NOT EXISTS geo_rejected_builds (
    build_id text PRIMARY KEY,
    reason text NOT NULL,
    rejected_at timestamptz NOT NULL DEFAULT now()
);
