




CREATE EXTENSION IF NOT EXISTS pg_trgm WITH SCHEMA public;



CREATE EXTENSION IF NOT EXISTS unaccent WITH SCHEMA public;



CREATE FUNCTION public.pms_fold(value text) RETURNS text
    LANGUAGE sql IMMUTABLE STRICT PARALLEL SAFE
    AS $$ SELECT public.unaccent('public.unaccent'::regdictionary, lower(value)) $$;





CREATE TABLE public.account_folders (
    id bigint NOT NULL,
    user_id integer NOT NULL,
    root_key text NOT NULL,
    relative_path text NOT NULL,
    created_at timestamp with time zone DEFAULT now() NOT NULL
);



ALTER TABLE public.account_folders ALTER COLUMN id ADD GENERATED ALWAYS AS IDENTITY (
    SEQUENCE NAME public.account_folders_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1
);



CREATE TABLE public.ai_providers (
    id bigint NOT NULL,
    kind text NOT NULL,
    label text NOT NULL,
    base_url text,
    model text NOT NULL,
    api_key_encrypted text,
    enabled boolean DEFAULT false NOT NULL,
    input_price numeric(12,4) DEFAULT 0 NOT NULL,
    output_price numeric(12,4) DEFAULT 0 NOT NULL,
    currency text DEFAULT 'USD'::text NOT NULL,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    CONSTRAINT ai_providers_input_price_check CHECK ((input_price >= (0)::numeric)),
    CONSTRAINT ai_providers_kind_check CHECK ((kind = ANY (ARRAY['openai'::text, 'anthropic'::text, 'gemini'::text, 'deepseek'::text, 'ollama'::text, 'openai_compatible'::text]))),
    CONSTRAINT ai_providers_output_price_check CHECK ((output_price >= (0)::numeric))
);



ALTER TABLE public.ai_providers ALTER COLUMN id ADD GENERATED ALWAYS AS IDENTITY (
    SEQUENCE NAME public.ai_providers_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1
);



CREATE TABLE public.ai_requests (
    id bigint NOT NULL,
    provider_id bigint,
    source_id bigint,
    purpose text NOT NULL,
    status text NOT NULL,
    input_tokens integer DEFAULT 0 NOT NULL,
    output_tokens integer DEFAULT 0 NOT NULL,
    estimated_cost numeric(14,6) DEFAULT 0 NOT NULL,
    error text,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    CONSTRAINT ai_requests_status_check CHECK ((status = ANY (ARRAY['ok'::text, 'failed'::text])))
);



ALTER TABLE public.ai_requests ALTER COLUMN id ADD GENERATED ALWAYS AS IDENTITY (
    SEQUENCE NAME public.ai_requests_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1
);



CREATE TABLE public.audit_events (
    id bigint NOT NULL,
    user_id integer,
    profile_id bigint,
    event text NOT NULL,
    ip inet,
    context jsonb DEFAULT '{}'::jsonb NOT NULL,
    created_at timestamp with time zone DEFAULT now() NOT NULL
);



ALTER TABLE public.audit_events ALTER COLUMN id ADD GENERATED ALWAYS AS IDENTITY (
    SEQUENCE NAME public.audit_events_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1
);



CREATE TABLE public.auth_groups_users (
    id integer NOT NULL,
    user_id integer NOT NULL,
    "group" character varying(255) NOT NULL,
    created_at timestamp without time zone NOT NULL
);



CREATE SEQUENCE public.auth_groups_users_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;



ALTER SEQUENCE public.auth_groups_users_id_seq OWNED BY public.auth_groups_users.id;



CREATE TABLE public.auth_identities (
    id integer NOT NULL,
    user_id integer NOT NULL,
    type character varying(255) NOT NULL,
    name character varying(255),
    secret character varying(255) NOT NULL,
    secret2 character varying(255),
    expires timestamp without time zone,
    extra text,
    force_reset smallint DEFAULT 0 NOT NULL,
    last_used_at timestamp without time zone,
    created_at timestamp without time zone,
    updated_at timestamp without time zone
);



CREATE SEQUENCE public.auth_identities_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;



ALTER SEQUENCE public.auth_identities_id_seq OWNED BY public.auth_identities.id;



CREATE TABLE public.auth_logins (
    id integer NOT NULL,
    ip_address character varying(255) NOT NULL,
    user_agent character varying(255),
    id_type character varying(255) NOT NULL,
    identifier character varying(255) NOT NULL,
    user_id integer,
    date timestamp without time zone NOT NULL,
    success smallint NOT NULL
);



CREATE SEQUENCE public.auth_logins_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;



ALTER SEQUENCE public.auth_logins_id_seq OWNED BY public.auth_logins.id;



CREATE TABLE public.auth_permissions_users (
    id integer NOT NULL,
    user_id integer NOT NULL,
    permission character varying(255) NOT NULL,
    created_at timestamp without time zone NOT NULL
);



CREATE SEQUENCE public.auth_permissions_users_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;



ALTER SEQUENCE public.auth_permissions_users_id_seq OWNED BY public.auth_permissions_users.id;



CREATE TABLE public.auth_remember_tokens (
    id integer NOT NULL,
    selector character varying(255) NOT NULL,
    "hashedValidator" character varying(255) NOT NULL,
    user_id integer NOT NULL,
    expires timestamp without time zone NOT NULL,
    created_at timestamp without time zone NOT NULL,
    updated_at timestamp without time zone NOT NULL
);



CREATE SEQUENCE public.auth_remember_tokens_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;



ALTER SEQUENCE public.auth_remember_tokens_id_seq OWNED BY public.auth_remember_tokens.id;



CREATE TABLE public.auth_token_logins (
    id integer NOT NULL,
    ip_address character varying(255) NOT NULL,
    user_agent character varying(255),
    id_type character varying(255) NOT NULL,
    identifier character varying(255) NOT NULL,
    user_id integer,
    date timestamp without time zone NOT NULL,
    success smallint NOT NULL
);



CREATE SEQUENCE public.auth_token_logins_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;



ALTER SEQUENCE public.auth_token_logins_id_seq OWNED BY public.auth_token_logins.id;



CREATE TABLE public.ci_sessions (
    id character varying(128) NOT NULL,
    ip_address inet NOT NULL,
    "timestamp" timestamp with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    data bytea DEFAULT '\x'::bytea NOT NULL
);



CREATE TABLE public.collections (
    id bigint NOT NULL,
    tmdb_id integer NOT NULL,
    name text NOT NULL,
    sort_name text NOT NULL,
    search_name text NOT NULL,
    overview text,
    fetched_at timestamp with time zone NOT NULL,
    details_fetched_at timestamp with time zone,
    details_attempted_at timestamp with time zone,
    CONSTRAINT collections_name_check CHECK ((name <> ''::text))
);



ALTER TABLE public.collections ALTER COLUMN id ADD GENERATED ALWAYS AS IDENTITY (
    SEQUENCE NAME public.collections_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1
);



CREATE TABLE public.credits (
    id bigint NOT NULL,
    title_id bigint NOT NULL,
    person_id bigint NOT NULL,
    role text NOT NULL,
    character_name text,
    "position" integer NOT NULL,
    CONSTRAINT credits_role_check CHECK ((role = ANY (ARRAY['actor'::text, 'director'::text, 'writer'::text])))
);



ALTER TABLE public.credits ALTER COLUMN id ADD GENERATED ALWAYS AS IDENTITY (
    SEQUENCE NAME public.credits_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1
);



CREATE TABLE public.download_tasks (
    id bigint NOT NULL,
    source_id bigint NOT NULL,
    external_item_id bigint NOT NULL,
    url text NOT NULL,
    status text DEFAULT 'queued'::text NOT NULL,
    requires_approval boolean DEFAULT false NOT NULL,
    approved_by integer,
    approved_at timestamp with time zone,
    expected_sha256 text,
    size_bytes bigint,
    sha256 text,
    destination_path text,
    error text,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    started_at timestamp with time zone,
    finished_at timestamp with time zone,
    CONSTRAINT download_tasks_expected_sha256_check CHECK ((expected_sha256 ~ '^[0-9a-f]{64}$'::text)),
    CONSTRAINT download_tasks_size_bytes_check CHECK ((size_bytes >= 0)),
    CONSTRAINT download_tasks_status_check CHECK ((status = ANY (ARRAY['awaiting_approval'::text, 'queued'::text, 'running'::text, 'completed'::text, 'failed'::text, 'refused'::text])))
);



ALTER TABLE public.download_tasks ALTER COLUMN id ADD GENERATED ALWAYS AS IDENTITY (
    SEQUENCE NAME public.download_tasks_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1
);



CREATE TABLE public.external_items (
    id bigint NOT NULL,
    source_id bigint NOT NULL,
    kind text NOT NULL,
    external_key text NOT NULL,
    name text NOT NULL,
    season_number integer,
    episode_number integer,
    published_at timestamp with time zone,
    canonical_url text NOT NULL,
    enclosure_url text,
    series_id bigint,
    match_status text DEFAULT 'pending'::text NOT NULL,
    first_seen_at timestamp with time zone DEFAULT now() NOT NULL,
    last_seen_at timestamp with time zone DEFAULT now() NOT NULL,
    found_by text,
    CONSTRAINT external_items_episode_number_check CHECK ((episode_number >= 0)),
    CONSTRAINT external_items_found_by_check CHECK ((found_by = ANY (ARRAY['api'::text, 'wordpress'::text, 'feed'::text, 'structured'::text, 'rules'::text]))),
    CONSTRAINT external_items_kind_check CHECK ((kind = ANY (ARRAY['movie'::text, 'show'::text, 'season'::text, 'episode'::text]))),
    CONSTRAINT external_items_match_status_check CHECK ((match_status = ANY (ARRAY['pending'::text, 'matched'::text, 'review'::text, 'ignored'::text]))),
    CONSTRAINT external_items_season_number_check CHECK ((season_number >= 0))
);



ALTER TABLE public.external_items ALTER COLUMN id ADD GENERATED ALWAYS AS IDENTITY (
    SEQUENCE NAME public.external_items_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1
);



CREATE TABLE public.external_sources (
    id bigint NOT NULL,
    name text NOT NULL,
    base_url text NOT NULL,
    allowed_hosts jsonb DEFAULT '[]'::jsonb NOT NULL,
    download_hosts jsonb DEFAULT '[]'::jsonb NOT NULL,
    enabled boolean DEFAULT false NOT NULL,
    method text,
    method_config jsonb DEFAULT '{}'::jsonb NOT NULL,
    scan_interval_minutes integer DEFAULT 720 NOT NULL,
    next_scan_at timestamp with time zone,
    status text DEFAULT 'ok'::text NOT NULL,
    terms_confirmed_by integer,
    terms_confirmed_at timestamp with time zone,
    ai_allowed boolean DEFAULT false NOT NULL,
    download_authorized boolean DEFAULT false NOT NULL,
    authorization_basis text,
    authorized_by integer,
    authorized_at timestamp with time zone,
    credentials_encrypted text,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    consecutive_bad_runs integer DEFAULT 0 NOT NULL,
    regeneration_attempts integer DEFAULT 0 NOT NULL,
    regeneration_cooldown_until timestamp with time zone,
    auto_activate boolean DEFAULT false NOT NULL,
    last_item_count integer DEFAULT 0 NOT NULL,
    last_scan_at timestamp with time zone,
    ai_provider_id bigint,
    CONSTRAINT external_sources_consecutive_bad_runs_check CHECK ((consecutive_bad_runs >= 0)),
    CONSTRAINT external_sources_last_item_count_check CHECK ((last_item_count >= 0)),
    CONSTRAINT external_sources_method_check CHECK ((method = ANY (ARRAY['api'::text, 'wordpress'::text, 'feed'::text, 'structured'::text, 'rules'::text]))),
    CONSTRAINT external_sources_regeneration_attempts_check CHECK ((regeneration_attempts >= 0)),
    CONSTRAINT external_sources_scan_interval_minutes_check CHECK ((scan_interval_minutes >= 60)),
    CONSTRAINT external_sources_status_check CHECK ((status = ANY (ARRAY['ok'::text, 'degraded'::text, 'blocked'::text, 'needs_attention'::text])))
);



ALTER TABLE public.external_sources ALTER COLUMN id ADD GENERATED ALWAYS AS IDENTITY (
    SEQUENCE NAME public.external_sources_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1
);



CREATE TABLE public.extraction_rule_sets (
    id bigint NOT NULL,
    source_id bigint NOT NULL,
    page_type text NOT NULL,
    version integer NOT NULL,
    schema_version integer NOT NULL,
    rules jsonb NOT NULL,
    origin text NOT NULL,
    status text NOT NULL,
    validation_report jsonb DEFAULT '{}'::jsonb NOT NULL,
    structure_fingerprint text,
    ai_request_id bigint,
    approved_by integer,
    activated_at timestamp with time zone,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    CONSTRAINT extraction_rule_sets_origin_check CHECK ((origin = ANY (ARRAY['ai'::text, 'manual'::text]))),
    CONSTRAINT extraction_rule_sets_status_check CHECK ((status = ANY (ARRAY['candidate'::text, 'active'::text, 'degraded'::text, 'retired'::text, 'rejected'::text])))
);



ALTER TABLE public.extraction_rule_sets ALTER COLUMN id ADD GENERATED ALWAYS AS IDENTITY (
    SEQUENCE NAME public.extraction_rule_sets_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1
);



CREATE TABLE public.favorites (
    profile_id bigint NOT NULL,
    title_id bigint NOT NULL,
    created_at timestamp with time zone DEFAULT now() NOT NULL
);



CREATE TABLE public.genres (
    id bigint NOT NULL,
    tmdb_id integer NOT NULL,
    name text NOT NULL,
    fetched_at timestamp with time zone NOT NULL
);



ALTER TABLE public.genres ALTER COLUMN id ADD GENERATED ALWAYS AS IDENTITY (
    SEQUENCE NAME public.genres_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1
);



CREATE TABLE public.health_reports (
    id smallint DEFAULT 1 NOT NULL,
    results jsonb NOT NULL,
    checked_at timestamp with time zone DEFAULT now() NOT NULL,
    CONSTRAINT health_reports_id_check CHECK ((id = 1))
);



CREATE TABLE public.images (
    id bigint NOT NULL,
    title_id bigint,
    kind text NOT NULL,
    source text DEFAULT 'tmdb'::text NOT NULL,
    remote_path text,
    local_name text,
    width integer,
    height integer,
    attempted_at timestamp with time zone,
    fetched_at timestamp with time zone,
    collection_id bigint,
    CONSTRAINT images_collection_kind CHECK (((collection_id IS NULL) OR (kind = ANY (ARRAY['poster'::text, 'backdrop'::text])))),
    CONSTRAINT images_kind_check CHECK ((kind = ANY (ARRAY['poster'::text, 'backdrop'::text, 'still'::text, 'portrait'::text]))),
    CONSTRAINT images_owner CHECK (((title_id IS NULL) <> (collection_id IS NULL))),
    CONSTRAINT images_source_check CHECK ((source = ANY (ARRAY['tmdb'::text, 'manual'::text])))
);



ALTER TABLE public.images ALTER COLUMN id ADD GENERATED ALWAYS AS IDENTITY (
    SEQUENCE NAME public.images_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1
);



CREATE TABLE public.jobs (
    id bigint NOT NULL,
    queue text DEFAULT 'default'::text NOT NULL,
    type text NOT NULL,
    payload jsonb DEFAULT '{}'::jsonb NOT NULL,
    status text DEFAULT 'queued'::text NOT NULL,
    priority smallint DEFAULT 0 NOT NULL,
    attempts integer DEFAULT 0 NOT NULL,
    max_attempts integer DEFAULT 3 NOT NULL,
    available_at timestamp with time zone DEFAULT now() NOT NULL,
    reservation text,
    reserved_at timestamp with time zone,
    heartbeat_at timestamp with time zone,
    cancel_requested_at timestamp with time zone,
    progress smallint DEFAULT 0 NOT NULL,
    dedupe_key text,
    error text,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    updated_at timestamp with time zone DEFAULT now() NOT NULL,
    note text,
    CONSTRAINT jobs_attempts_check CHECK ((attempts >= 0)),
    CONSTRAINT jobs_max_attempts_check CHECK ((max_attempts > 0)),
    CONSTRAINT jobs_progress_check CHECK (((progress >= 0) AND (progress <= 100))),
    CONSTRAINT jobs_status_check CHECK ((status = ANY (ARRAY['queued'::text, 'running'::text, 'done'::text, 'failed'::text, 'cancelled'::text])))
);



ALTER TABLE public.jobs ALTER COLUMN id ADD GENERATED ALWAYS AS IDENTITY (
    SEQUENCE NAME public.jobs_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1
);



CREATE TABLE public.libraries (
    id bigint NOT NULL,
    name text NOT NULL,
    kind text NOT NULL,
    enabled boolean DEFAULT true NOT NULL,
    scan_interval_minutes integer,
    last_scanned_at timestamp with time zone,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    updated_at timestamp with time zone DEFAULT now() NOT NULL,
    owner_user_id integer,
    shared_all boolean DEFAULT false NOT NULL,
    CONSTRAINT libraries_kind_check CHECK ((kind = ANY (ARRAY['movies'::text, 'shows'::text]))),
    CONSTRAINT libraries_name_check CHECK (((char_length(name) >= 1) AND (char_length(name) <= 100))),
    CONSTRAINT libraries_scan_interval_minutes_check CHECK ((scan_interval_minutes >= 5))
);



ALTER TABLE public.libraries ALTER COLUMN id ADD GENERATED ALWAYS AS IDENTITY (
    SEQUENCE NAME public.libraries_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1
);



CREATE TABLE public.library_folders (
    id bigint NOT NULL,
    library_id bigint NOT NULL,
    root_key text NOT NULL,
    relative_path text NOT NULL,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    updated_at timestamp with time zone DEFAULT now() NOT NULL
);



ALTER TABLE public.library_folders ALTER COLUMN id ADD GENERATED ALWAYS AS IDENTITY (
    SEQUENCE NAME public.library_folders_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1
);



CREATE TABLE public.library_shares (
    library_id bigint NOT NULL,
    user_id integer NOT NULL,
    created_at timestamp with time zone DEFAULT now() NOT NULL
);



CREATE TABLE public.media_files (
    id bigint NOT NULL,
    library_folder_id bigint NOT NULL,
    relative_path text NOT NULL,
    size_bytes bigint NOT NULL,
    modified_at timestamp with time zone NOT NULL,
    fingerprint text,
    container text,
    duration_ms bigint,
    bitrate bigint,
    status text DEFAULT 'present'::text NOT NULL,
    missing_since timestamp with time zone,
    probed_at timestamp with time zone,
    parsed jsonb,
    match_status text DEFAULT 'pending'::text NOT NULL,
    match_confidence real,
    last_error text,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    updated_at timestamp with time zone DEFAULT now() NOT NULL,
    CONSTRAINT media_files_check CHECK (((status = 'missing'::text) = (missing_since IS NOT NULL))),
    CONSTRAINT media_files_match_status_check CHECK ((match_status = ANY (ARRAY['pending'::text, 'matched'::text, 'review'::text, 'manual'::text, 'ignored'::text]))),
    CONSTRAINT media_files_status_check CHECK ((status = ANY (ARRAY['present'::text, 'missing'::text, 'error'::text])))
);



ALTER TABLE public.media_files ALTER COLUMN id ADD GENERATED ALWAYS AS IDENTITY (
    SEQUENCE NAME public.media_files_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1
);



CREATE TABLE public.media_streams (
    id bigint NOT NULL,
    media_file_id bigint NOT NULL,
    stream_index integer NOT NULL,
    kind text NOT NULL,
    codec text NOT NULL,
    profile text,
    level integer,
    width integer,
    height integer,
    bit_depth smallint,
    frame_rate real,
    hdr_format text,
    channels smallint,
    language text,
    label text,
    is_default boolean DEFAULT false NOT NULL,
    is_forced boolean DEFAULT false NOT NULL,
    CONSTRAINT media_streams_hdr_format_check CHECK ((hdr_format = ANY (ARRAY['hdr10'::text, 'hlg'::text, 'dolby_vision'::text]))),
    CONSTRAINT media_streams_kind_check CHECK ((kind = ANY (ARRAY['video'::text, 'audio'::text, 'subtitle'::text])))
);



ALTER TABLE public.media_streams ALTER COLUMN id ADD GENERATED ALWAYS AS IDENTITY (
    SEQUENCE NAME public.media_streams_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1
);



CREATE TABLE public.migrations (
    id bigint NOT NULL,
    version character varying(255) NOT NULL,
    class character varying(255) NOT NULL,
    "group" character varying(255) NOT NULL,
    namespace character varying(255) NOT NULL,
    "time" integer NOT NULL,
    batch integer NOT NULL
);



CREATE SEQUENCE public.migrations_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;



ALTER SEQUENCE public.migrations_id_seq OWNED BY public.migrations.id;



CREATE TABLE public.page_samples (
    id bigint NOT NULL,
    source_id bigint NOT NULL,
    page_type text NOT NULL,
    url text NOT NULL,
    content_reduced text NOT NULL,
    fetched_at timestamp with time zone DEFAULT now() NOT NULL
);



ALTER TABLE public.page_samples ALTER COLUMN id ADD GENERATED ALWAYS AS IDENTITY (
    SEQUENCE NAME public.page_samples_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1
);



CREATE TABLE public.people (
    id bigint NOT NULL,
    tmdb_id integer NOT NULL,
    name text NOT NULL,
    fetched_at timestamp with time zone NOT NULL
);



ALTER TABLE public.people ALTER COLUMN id ADD GENERATED ALWAYS AS IDENTITY (
    SEQUENCE NAME public.people_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1
);



CREATE TABLE public.playback_progress (
    profile_id bigint NOT NULL,
    title_id bigint NOT NULL,
    media_file_id bigint,
    position_ms bigint NOT NULL,
    duration_ms bigint,
    state text NOT NULL,
    play_count integer DEFAULT 0 NOT NULL,
    last_played_at timestamp with time zone NOT NULL,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    updated_at timestamp with time zone DEFAULT now() NOT NULL,
    CONSTRAINT playback_progress_duration_ms_check CHECK ((duration_ms > 0)),
    CONSTRAINT playback_progress_play_count_check CHECK ((play_count >= 0)),
    CONSTRAINT playback_progress_position_ms_check CHECK ((position_ms >= 0)),
    CONSTRAINT playback_progress_state_check CHECK ((state = ANY (ARRAY['partial'::text, 'watched'::text])))
);



CREATE TABLE public.playback_sessions (
    id uuid NOT NULL,
    token_hash text NOT NULL,
    media_root_key text NOT NULL,
    relative_path text NOT NULL,
    target text NOT NULL,
    mode text NOT NULL,
    created_at timestamp with time zone NOT NULL,
    last_seen_at timestamp with time zone NOT NULL,
    expires_at timestamp with time zone NOT NULL,
    revoked_at timestamp with time zone,
    status text DEFAULT 'created'::text NOT NULL,
    generation integer DEFAULT 1 NOT NULL,
    start_offset_ms bigint DEFAULT 0 NOT NULL,
    actual_offset_ms bigint,
    audio_stream_index integer,
    process_id integer,
    error text,
    user_id integer,
    profile_id bigint,
    media_file_id bigint,
    subtitle_id bigint,
    auth_mark text,
    audio_channels smallint,
    CONSTRAINT playback_sessions_mode_check CHECK ((mode = ANY (ARRAY['direct'::text, 'remux'::text, 'audio_transcode'::text, 'video_transcode'::text]))),
    CONSTRAINT playback_sessions_owner CHECK ((num_nonnulls(user_id, profile_id, media_file_id, auth_mark) = ANY (ARRAY[0, 4]))),
    CONSTRAINT playback_sessions_status_check CHECK ((status = ANY (ARRAY['created'::text, 'active'::text, 'complete'::text, 'idle'::text, 'failed'::text, 'stopped'::text]))),
    CONSTRAINT playback_sessions_target_check CHECK ((target = ANY (ARRAY['browser'::text, 'cast'::text])))
);



CREATE TABLE public.profiles (
    id bigint NOT NULL,
    user_id integer NOT NULL,
    name text NOT NULL,
    avatar text NOT NULL,
    pin_hash text,
    pin_failed_attempts smallint DEFAULT 0 NOT NULL,
    pin_lockouts smallint DEFAULT 0 NOT NULL,
    pin_locked_until timestamp with time zone,
    locale text DEFAULT 'en'::text NOT NULL,
    preferred_audio_lang text,
    preferred_subtitle_lang text,
    subtitle_mode text DEFAULT 'off'::text NOT NULL,
    view_mode text DEFAULT 'grid'::text NOT NULL,
    autoplay_next boolean DEFAULT true NOT NULL,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    updated_at timestamp with time zone DEFAULT now() NOT NULL,
    CONSTRAINT profiles_name_check CHECK (((char_length(name) >= 1) AND (char_length(name) <= 30))),
    CONSTRAINT profiles_subtitle_mode_check CHECK ((subtitle_mode = ANY (ARRAY['off'::text, 'forced'::text, 'always'::text]))),
    CONSTRAINT profiles_view_mode_check CHECK ((view_mode = ANY (ARRAY['grid'::text, 'list'::text])))
);



ALTER TABLE public.profiles ALTER COLUMN id ADD GENERATED ALWAYS AS IDENTITY (
    SEQUENCE NAME public.profiles_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1
);



CREATE TABLE public.scan_runs (
    id bigint NOT NULL,
    library_id bigint NOT NULL,
    kind text NOT NULL,
    status text DEFAULT 'running'::text NOT NULL,
    started_at timestamp with time zone DEFAULT now() NOT NULL,
    finished_at timestamp with time zone,
    files_seen integer DEFAULT 0 NOT NULL,
    files_added integer DEFAULT 0 NOT NULL,
    files_changed integer DEFAULT 0 NOT NULL,
    files_moved integer DEFAULT 0 NOT NULL,
    files_missing integer DEFAULT 0 NOT NULL,
    errors integer DEFAULT 0 NOT NULL,
    message text,
    CONSTRAINT scan_runs_kind_check CHECK ((kind = ANY (ARRAY['full'::text, 'incremental'::text]))),
    CONSTRAINT scan_runs_status_check CHECK ((status = ANY (ARRAY['running'::text, 'completed'::text, 'incomplete'::text, 'failed'::text, 'cancelled'::text])))
);



ALTER TABLE public.scan_runs ALTER COLUMN id ADD GENERATED ALWAYS AS IDENTITY (
    SEQUENCE NAME public.scan_runs_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1
);



CREATE TABLE public.series_follows (
    profile_id bigint NOT NULL,
    series_id bigint NOT NULL,
    include_specials boolean DEFAULT false NOT NULL,
    created_at timestamp with time zone DEFAULT now() NOT NULL
);



CREATE TABLE public.settings (
    id integer NOT NULL,
    class character varying(255) NOT NULL,
    key character varying(255) NOT NULL,
    value text,
    type character varying(31) DEFAULT 'string'::character varying NOT NULL,
    created_at timestamp without time zone NOT NULL,
    updated_at timestamp without time zone NOT NULL,
    context character varying(255)
);



CREATE SEQUENCE public.settings_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;



ALTER SEQUENCE public.settings_id_seq OWNED BY public.settings.id;



CREATE TABLE public.source_hosts (
    host text NOT NULL,
    last_request_at bigint DEFAULT 0 NOT NULL,
    day text DEFAULT ''::text NOT NULL,
    day_requests integer DEFAULT 0 NOT NULL,
    not_before bigint DEFAULT 0 NOT NULL,
    blocked_reason text,
    robots_text text,
    robots_fetched_at bigint DEFAULT 0 NOT NULL
);



CREATE TABLE public.source_scan_runs (
    id bigint NOT NULL,
    source_id bigint NOT NULL,
    rule_set_id bigint,
    status text DEFAULT 'running'::text NOT NULL,
    method text,
    items_found integer DEFAULT 0 NOT NULL,
    items_added integer DEFAULT 0 NOT NULL,
    message text,
    started_at timestamp with time zone DEFAULT now() NOT NULL,
    finished_at timestamp with time zone,
    CONSTRAINT source_scan_runs_status_check CHECK ((status = ANY (ARRAY['running'::text, 'ok'::text, 'bad'::text, 'error'::text, 'blocked'::text])))
);



ALTER TABLE public.source_scan_runs ALTER COLUMN id ADD GENERATED ALWAYS AS IDENTITY (
    SEQUENCE NAME public.source_scan_runs_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1
);



CREATE TABLE public.subtitle_downloads (
    id bigint NOT NULL,
    media_file_id bigint NOT NULL,
    profile_id bigint,
    provider text NOT NULL,
    candidate_id text NOT NULL,
    language text NOT NULL,
    candidate jsonb NOT NULL,
    status text NOT NULL,
    error_code text,
    subtitle_id bigint,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    updated_at timestamp with time zone DEFAULT now() NOT NULL,
    CONSTRAINT subtitle_downloads_status_check CHECK ((status = ANY (ARRAY['queued'::text, 'ready'::text, 'failed'::text])))
);



ALTER TABLE public.subtitle_downloads ALTER COLUMN id ADD GENERATED ALWAYS AS IDENTITY (
    SEQUENCE NAME public.subtitle_downloads_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1
);



CREATE TABLE public.subtitle_searches (
    id bigint NOT NULL,
    media_file_id bigint NOT NULL,
    provider text NOT NULL,
    language text NOT NULL,
    query jsonb NOT NULL,
    status text NOT NULL,
    error_code text,
    results jsonb DEFAULT '[]'::jsonb NOT NULL,
    requested_at timestamp with time zone DEFAULT now() NOT NULL,
    fetched_at timestamp with time zone,
    CONSTRAINT subtitle_searches_status_check CHECK ((status = ANY (ARRAY['pending'::text, 'ready'::text, 'failed'::text])))
);



ALTER TABLE public.subtitle_searches ALTER COLUMN id ADD GENERATED ALWAYS AS IDENTITY (
    SEQUENCE NAME public.subtitle_searches_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1
);



CREATE TABLE public.subtitles (
    id bigint NOT NULL,
    media_file_id bigint NOT NULL,
    source text NOT NULL,
    stream_index integer,
    relative_path text,
    format text NOT NULL,
    is_text boolean,
    language text,
    is_forced boolean DEFAULT false NOT NULL,
    is_sdh boolean DEFAULT false NOT NULL,
    cache_status text DEFAULT 'none'::text NOT NULL,
    cache_name text,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    updated_at timestamp with time zone DEFAULT now() NOT NULL,
    CONSTRAINT subtitles_cache_status_check CHECK ((cache_status = ANY (ARRAY['none'::text, 'pending'::text, 'ready'::text, 'failed'::text]))),
    CONSTRAINT subtitles_check CHECK ((((source = 'embedded'::text) AND (stream_index IS NOT NULL) AND (relative_path IS NULL)) OR ((source = ANY (ARRAY['external'::text, 'downloaded'::text])) AND (stream_index IS NULL) AND (relative_path IS NOT NULL)))),
    CONSTRAINT subtitles_source_check CHECK ((source = ANY (ARRAY['embedded'::text, 'external'::text, 'downloaded'::text])))
);



ALTER TABLE public.subtitles ALTER COLUMN id ADD GENERATED ALWAYS AS IDENTITY (
    SEQUENCE NAME public.subtitles_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1
);



CREATE TABLE public.title_files (
    title_id bigint NOT NULL,
    media_file_id bigint NOT NULL,
    part_number smallint DEFAULT 1 NOT NULL,
    version_label text,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    CONSTRAINT title_files_part_number_check CHECK ((part_number >= 1))
);



CREATE TABLE public.title_genres (
    title_id bigint NOT NULL,
    genre_id bigint NOT NULL
);



CREATE TABLE public.title_matches (
    title_id bigint NOT NULL,
    status text NOT NULL,
    reason text,
    confidence real,
    candidates jsonb DEFAULT '[]'::jsonb NOT NULL,
    fetched_at timestamp with time zone NOT NULL,
    CONSTRAINT title_matches_confidence_check CHECK (((confidence >= (0)::double precision) AND (confidence <= (1)::double precision))),
    CONSTRAINT title_matches_status_check CHECK ((status = ANY (ARRAY['matched'::text, 'needs_review'::text, 'no_candidates'::text])))
);



CREATE TABLE public.titles (
    id bigint NOT NULL,
    kind text NOT NULL,
    parent_id bigint,
    library_id bigint,
    match_key text,
    name text NOT NULL,
    sort_name text NOT NULL,
    search_name text NOT NULL,
    season_number integer,
    episode_number integer,
    year smallint,
    match_locked boolean DEFAULT false NOT NULL,
    added_at timestamp with time zone DEFAULT now() NOT NULL,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    updated_at timestamp with time zone DEFAULT now() NOT NULL,
    recognized_name text DEFAULT ''::text NOT NULL,
    original_name text,
    release_date date,
    runtime_ms bigint,
    overview text,
    rating numeric(3,1),
    content_rating text,
    tmdb_id integer,
    locked_fields jsonb DEFAULT '[]'::jsonb NOT NULL,
    metadata_status text DEFAULT 'pending'::text NOT NULL,
    metadata_attempted_at timestamp with time zone,
    metadata_fetched_at timestamp with time zone,
    collection_id bigint,
    collection_checked boolean DEFAULT false NOT NULL,
    CONSTRAINT titles_check CHECK (
CASE kind
    WHEN 'season'::text THEN ((parent_id IS NOT NULL) AND (library_id IS NULL) AND (season_number IS NOT NULL) AND (episode_number IS NULL))
    WHEN 'episode'::text THEN ((parent_id IS NOT NULL) AND (library_id IS NULL) AND (season_number IS NOT NULL) AND (episode_number IS NOT NULL))
    ELSE ((parent_id IS NULL) AND (library_id IS NOT NULL) AND (season_number IS NULL) AND (episode_number IS NULL) AND (name <> ''::text))
END),
    CONSTRAINT titles_collection_movie CHECK (((collection_id IS NULL) OR (kind = 'movie'::text))),
    CONSTRAINT titles_episode_number_check CHECK ((episode_number >= 0)),
    CONSTRAINT titles_kind_check CHECK ((kind = ANY (ARRAY['movie'::text, 'show'::text, 'season'::text, 'episode'::text]))),
    CONSTRAINT titles_metadata_status_check CHECK ((metadata_status = ANY (ARRAY['pending'::text, 'matched'::text, 'review'::text, 'none'::text, 'failed'::text]))),
    CONSTRAINT titles_runtime_ms_check CHECK ((runtime_ms > 0)),
    CONSTRAINT titles_season_number_check CHECK ((season_number >= 0))
);



ALTER TABLE public.titles ALTER COLUMN id ADD GENERATED ALWAYS AS IDENTITY (
    SEQUENCE NAME public.titles_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1
);



CREATE TABLE public.tracked_episodes (
    series_id bigint NOT NULL,
    season_number integer NOT NULL,
    episode_number integer NOT NULL,
    air_date date,
    published_at timestamp with time zone,
    title_id bigint,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    CONSTRAINT tracked_episodes_episode_number_check CHECK ((episode_number >= 0)),
    CONSTRAINT tracked_episodes_season_number_check CHECK ((season_number >= 0))
);



CREATE TABLE public.tracked_series (
    id bigint NOT NULL,
    title_id bigint,
    name text NOT NULL,
    search_name text NOT NULL,
    tmdb_id integer,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    CONSTRAINT tracked_series_name_check CHECK (((char_length(name) >= 1) AND (char_length(name) <= 200)))
);



ALTER TABLE public.tracked_series ALTER COLUMN id ADD GENERATED ALWAYS AS IDENTITY (
    SEQUENCE NAME public.tracked_series_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1
);



CREATE TABLE public.users (
    id integer NOT NULL,
    username character varying(30),
    status character varying(255),
    status_message character varying(255),
    active smallint DEFAULT 0 NOT NULL,
    last_active timestamp without time zone,
    created_at timestamp without time zone,
    updated_at timestamp without time zone,
    deleted_at timestamp without time zone
);



CREATE SEQUENCE public.users_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;



ALTER SEQUENCE public.users_id_seq OWNED BY public.users.id;



CREATE TABLE public.watch_history (
    id bigint NOT NULL,
    profile_id bigint NOT NULL,
    title_id bigint NOT NULL,
    started_at timestamp with time zone NOT NULL,
    ended_at timestamp with time zone NOT NULL,
    completed boolean DEFAULT false NOT NULL,
    target text NOT NULL,
    CONSTRAINT watch_history_target_check CHECK ((target = ANY (ARRAY['browser'::text, 'cast'::text])))
);



ALTER TABLE public.watch_history ALTER COLUMN id ADD GENERATED ALWAYS AS IDENTITY (
    SEQUENCE NAME public.watch_history_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1
);



CREATE TABLE public.watchlist_items (
    profile_id bigint NOT NULL,
    title_id bigint NOT NULL,
    created_at timestamp with time zone DEFAULT now() NOT NULL
);



ALTER TABLE ONLY public.auth_groups_users ALTER COLUMN id SET DEFAULT nextval('public.auth_groups_users_id_seq'::regclass);



ALTER TABLE ONLY public.auth_identities ALTER COLUMN id SET DEFAULT nextval('public.auth_identities_id_seq'::regclass);



ALTER TABLE ONLY public.auth_logins ALTER COLUMN id SET DEFAULT nextval('public.auth_logins_id_seq'::regclass);



ALTER TABLE ONLY public.auth_permissions_users ALTER COLUMN id SET DEFAULT nextval('public.auth_permissions_users_id_seq'::regclass);



ALTER TABLE ONLY public.auth_remember_tokens ALTER COLUMN id SET DEFAULT nextval('public.auth_remember_tokens_id_seq'::regclass);



ALTER TABLE ONLY public.auth_token_logins ALTER COLUMN id SET DEFAULT nextval('public.auth_token_logins_id_seq'::regclass);



ALTER TABLE ONLY public.migrations ALTER COLUMN id SET DEFAULT nextval('public.migrations_id_seq'::regclass);



ALTER TABLE ONLY public.settings ALTER COLUMN id SET DEFAULT nextval('public.settings_id_seq'::regclass);



ALTER TABLE ONLY public.users ALTER COLUMN id SET DEFAULT nextval('public.users_id_seq'::regclass);



ALTER TABLE ONLY public.account_folders
    ADD CONSTRAINT account_folders_pkey PRIMARY KEY (id);



ALTER TABLE ONLY public.account_folders
    ADD CONSTRAINT account_folders_user_id_root_key_relative_path_key UNIQUE (user_id, root_key, relative_path);



ALTER TABLE ONLY public.ai_providers
    ADD CONSTRAINT ai_providers_pkey PRIMARY KEY (id);



ALTER TABLE ONLY public.ai_requests
    ADD CONSTRAINT ai_requests_pkey PRIMARY KEY (id);



ALTER TABLE ONLY public.audit_events
    ADD CONSTRAINT audit_events_pkey PRIMARY KEY (id);



ALTER TABLE ONLY public.auth_identities
    ADD CONSTRAINT auth_identities_type_secret UNIQUE (type, secret);



ALTER TABLE ONLY public.auth_remember_tokens
    ADD CONSTRAINT auth_remember_tokens_selector UNIQUE (selector);



ALTER TABLE ONLY public.collections
    ADD CONSTRAINT collections_pkey PRIMARY KEY (id);



ALTER TABLE ONLY public.collections
    ADD CONSTRAINT collections_tmdb_id_key UNIQUE (tmdb_id);



ALTER TABLE ONLY public.credits
    ADD CONSTRAINT credits_pkey PRIMARY KEY (id);



ALTER TABLE ONLY public.download_tasks
    ADD CONSTRAINT download_tasks_external_item_id_key UNIQUE (external_item_id);



ALTER TABLE ONLY public.download_tasks
    ADD CONSTRAINT download_tasks_pkey PRIMARY KEY (id);



ALTER TABLE ONLY public.external_items
    ADD CONSTRAINT external_items_pkey PRIMARY KEY (id);



ALTER TABLE ONLY public.external_items
    ADD CONSTRAINT external_items_source_id_external_key_key UNIQUE (source_id, external_key);



ALTER TABLE ONLY public.external_sources
    ADD CONSTRAINT external_sources_pkey PRIMARY KEY (id);



ALTER TABLE ONLY public.extraction_rule_sets
    ADD CONSTRAINT extraction_rule_sets_pkey PRIMARY KEY (id);



ALTER TABLE ONLY public.extraction_rule_sets
    ADD CONSTRAINT extraction_rule_sets_source_id_page_type_version_key UNIQUE (source_id, page_type, version);



ALTER TABLE ONLY public.favorites
    ADD CONSTRAINT favorites_pkey PRIMARY KEY (profile_id, title_id);



ALTER TABLE ONLY public.genres
    ADD CONSTRAINT genres_pkey PRIMARY KEY (id);



ALTER TABLE ONLY public.genres
    ADD CONSTRAINT genres_tmdb_id_key UNIQUE (tmdb_id);



ALTER TABLE ONLY public.health_reports
    ADD CONSTRAINT health_reports_pkey PRIMARY KEY (id);



ALTER TABLE ONLY public.images
    ADD CONSTRAINT images_collection_unique UNIQUE (collection_id, kind);



ALTER TABLE ONLY public.images
    ADD CONSTRAINT images_local_name_key UNIQUE (local_name);



ALTER TABLE ONLY public.images
    ADD CONSTRAINT images_pkey PRIMARY KEY (id);



ALTER TABLE ONLY public.images
    ADD CONSTRAINT images_title_id_kind_key UNIQUE (title_id, kind);



ALTER TABLE ONLY public.jobs
    ADD CONSTRAINT jobs_pkey PRIMARY KEY (id);



ALTER TABLE ONLY public.libraries
    ADD CONSTRAINT libraries_pkey PRIMARY KEY (id);



ALTER TABLE ONLY public.library_folders
    ADD CONSTRAINT library_folders_pkey PRIMARY KEY (id);



ALTER TABLE ONLY public.library_folders
    ADD CONSTRAINT library_folders_root_key_relative_path_key UNIQUE (root_key, relative_path);



ALTER TABLE ONLY public.library_shares
    ADD CONSTRAINT library_shares_pkey PRIMARY KEY (library_id, user_id);



ALTER TABLE ONLY public.media_files
    ADD CONSTRAINT media_files_library_folder_id_relative_path_key UNIQUE (library_folder_id, relative_path);



ALTER TABLE ONLY public.media_files
    ADD CONSTRAINT media_files_pkey PRIMARY KEY (id);



ALTER TABLE ONLY public.media_streams
    ADD CONSTRAINT media_streams_media_file_id_stream_index_key UNIQUE (media_file_id, stream_index);



ALTER TABLE ONLY public.media_streams
    ADD CONSTRAINT media_streams_pkey PRIMARY KEY (id);



ALTER TABLE ONLY public.page_samples
    ADD CONSTRAINT page_samples_pkey PRIMARY KEY (id);



ALTER TABLE ONLY public.page_samples
    ADD CONSTRAINT page_samples_source_id_page_type_url_key UNIQUE (source_id, page_type, url);



ALTER TABLE ONLY public.people
    ADD CONSTRAINT people_pkey PRIMARY KEY (id);



ALTER TABLE ONLY public.people
    ADD CONSTRAINT people_tmdb_id_key UNIQUE (tmdb_id);



ALTER TABLE ONLY public.auth_groups_users
    ADD CONSTRAINT pk_auth_groups_users PRIMARY KEY (id);



ALTER TABLE ONLY public.auth_identities
    ADD CONSTRAINT pk_auth_identities PRIMARY KEY (id);



ALTER TABLE ONLY public.auth_logins
    ADD CONSTRAINT pk_auth_logins PRIMARY KEY (id);



ALTER TABLE ONLY public.auth_permissions_users
    ADD CONSTRAINT pk_auth_permissions_users PRIMARY KEY (id);



ALTER TABLE ONLY public.auth_remember_tokens
    ADD CONSTRAINT pk_auth_remember_tokens PRIMARY KEY (id);



ALTER TABLE ONLY public.auth_token_logins
    ADD CONSTRAINT pk_auth_token_logins PRIMARY KEY (id);



ALTER TABLE ONLY public.ci_sessions
    ADD CONSTRAINT pk_ci_sessions PRIMARY KEY (id);



ALTER TABLE ONLY public.migrations
    ADD CONSTRAINT pk_migrations PRIMARY KEY (id);



ALTER TABLE ONLY public.settings
    ADD CONSTRAINT pk_settings PRIMARY KEY (id);



ALTER TABLE ONLY public.users
    ADD CONSTRAINT pk_users PRIMARY KEY (id);



ALTER TABLE ONLY public.playback_progress
    ADD CONSTRAINT playback_progress_pkey PRIMARY KEY (profile_id, title_id);



ALTER TABLE ONLY public.playback_sessions
    ADD CONSTRAINT playback_sessions_pkey PRIMARY KEY (id);



ALTER TABLE ONLY public.playback_sessions
    ADD CONSTRAINT playback_sessions_token_hash_key UNIQUE (token_hash);



ALTER TABLE ONLY public.profiles
    ADD CONSTRAINT profiles_pkey PRIMARY KEY (id);



ALTER TABLE ONLY public.scan_runs
    ADD CONSTRAINT scan_runs_pkey PRIMARY KEY (id);



ALTER TABLE ONLY public.series_follows
    ADD CONSTRAINT series_follows_pkey PRIMARY KEY (profile_id, series_id);



ALTER TABLE ONLY public.source_hosts
    ADD CONSTRAINT source_hosts_pkey PRIMARY KEY (host);



ALTER TABLE ONLY public.source_scan_runs
    ADD CONSTRAINT source_scan_runs_pkey PRIMARY KEY (id);



ALTER TABLE ONLY public.subtitle_downloads
    ADD CONSTRAINT subtitle_downloads_pkey PRIMARY KEY (id);



ALTER TABLE ONLY public.subtitle_searches
    ADD CONSTRAINT subtitle_searches_media_file_id_provider_language_key UNIQUE (media_file_id, provider, language);



ALTER TABLE ONLY public.subtitle_searches
    ADD CONSTRAINT subtitle_searches_pkey PRIMARY KEY (id);



ALTER TABLE ONLY public.subtitles
    ADD CONSTRAINT subtitles_pkey PRIMARY KEY (id);



ALTER TABLE ONLY public.title_files
    ADD CONSTRAINT title_files_pkey PRIMARY KEY (title_id, media_file_id);



ALTER TABLE ONLY public.title_genres
    ADD CONSTRAINT title_genres_pkey PRIMARY KEY (title_id, genre_id);



ALTER TABLE ONLY public.title_matches
    ADD CONSTRAINT title_matches_pkey PRIMARY KEY (title_id);



ALTER TABLE ONLY public.titles
    ADD CONSTRAINT titles_pkey PRIMARY KEY (id);



ALTER TABLE ONLY public.tracked_episodes
    ADD CONSTRAINT tracked_episodes_pkey PRIMARY KEY (series_id, season_number, episode_number);



ALTER TABLE ONLY public.tracked_series
    ADD CONSTRAINT tracked_series_pkey PRIMARY KEY (id);



ALTER TABLE ONLY public.users
    ADD CONSTRAINT users_username UNIQUE (username);



ALTER TABLE ONLY public.watch_history
    ADD CONSTRAINT watch_history_pkey PRIMARY KEY (id);



ALTER TABLE ONLY public.watchlist_items
    ADD CONSTRAINT watchlist_items_pkey PRIMARY KEY (profile_id, title_id);



CREATE INDEX ai_requests_created ON public.ai_requests USING btree (created_at);



CREATE INDEX ai_requests_source ON public.ai_requests USING btree (source_id, created_at);



CREATE INDEX audit_events_created_at ON public.audit_events USING btree (created_at);



CREATE INDEX auth_identities_user_id ON public.auth_identities USING btree (user_id);



CREATE INDEX auth_logins_id_type_identifier ON public.auth_logins USING btree (id_type, identifier);



CREATE INDEX auth_logins_user_id ON public.auth_logins USING btree (user_id);



CREATE INDEX auth_token_logins_id_type_identifier ON public.auth_token_logins USING btree (id_type, identifier);



CREATE INDEX auth_token_logins_user_id ON public.auth_token_logins USING btree (user_id);



CREATE INDEX ci_sessions_timestamp ON public.ci_sessions USING btree ("timestamp");



CREATE INDEX credits_person ON public.credits USING btree (person_id);



CREATE INDEX credits_title ON public.credits USING btree (title_id);



CREATE INDEX download_tasks_status ON public.download_tasks USING btree (status);



CREATE INDEX external_items_published ON public.external_items USING btree (source_id, published_at DESC);



CREATE UNIQUE INDEX extraction_rule_sets_active ON public.extraction_rule_sets USING btree (source_id, page_type) WHERE (status = ANY (ARRAY['active'::text, 'degraded'::text]));



CREATE INDEX favorites_title ON public.favorites USING btree (title_id);



CREATE INDEX jobs_dedupe ON public.jobs USING btree (dedupe_key, id) WHERE (dedupe_key IS NOT NULL);



CREATE UNIQUE INDEX jobs_dedupe_active ON public.jobs USING btree (dedupe_key) WHERE ((dedupe_key IS NOT NULL) AND (status = ANY (ARRAY['queued'::text, 'running'::text])));



CREATE INDEX jobs_reserve ON public.jobs USING btree (queue, priority DESC, available_at, id) WHERE (status = 'queued'::text);



CREATE INDEX jobs_status_updated ON public.jobs USING btree (status, updated_at);



CREATE UNIQUE INDEX libraries_owner_name ON public.libraries USING btree (COALESCE(owner_user_id, 0), lower(name));



CREATE INDEX library_folders_library ON public.library_folders USING btree (library_id);



CREATE INDEX library_shares_user ON public.library_shares USING btree (user_id);



CREATE INDEX media_files_fingerprint ON public.media_files USING btree (fingerprint);



CREATE INDEX media_files_match_status ON public.media_files USING btree (match_status);



CREATE INDEX people_search ON public.people USING gin (public.pms_fold(name) public.gin_trgm_ops);



CREATE INDEX playback_progress_file ON public.playback_progress USING btree (media_file_id);



CREATE INDEX playback_progress_recent ON public.playback_progress USING btree (profile_id, last_played_at DESC);



CREATE INDEX playback_progress_title ON public.playback_progress USING btree (title_id);



CREATE INDEX playback_sessions_file ON public.playback_sessions USING btree (media_file_id);



CREATE INDEX playback_sessions_profile ON public.playback_sessions USING btree (profile_id);



CREATE INDEX playback_sessions_user ON public.playback_sessions USING btree (user_id);



CREATE UNIQUE INDEX profiles_user_name ON public.profiles USING btree (user_id, lower(name));



CREATE INDEX scan_runs_library ON public.scan_runs USING btree (library_id, started_at DESC);



CREATE INDEX series_follows_series ON public.series_follows USING btree (series_id);



CREATE INDEX source_scan_runs_source ON public.source_scan_runs USING btree (source_id, started_at DESC);



CREATE INDEX subtitle_downloads_created ON public.subtitle_downloads USING btree (created_at);



CREATE INDEX subtitle_downloads_file ON public.subtitle_downloads USING btree (media_file_id, provider, candidate_id);



CREATE UNIQUE INDEX subtitles_downloaded ON public.subtitles USING btree (media_file_id, relative_path) WHERE (source = 'downloaded'::text);



CREATE UNIQUE INDEX subtitles_path ON public.subtitles USING btree (media_file_id, relative_path) WHERE (source = 'external'::text);



CREATE UNIQUE INDEX subtitles_stream ON public.subtitles USING btree (media_file_id, stream_index) WHERE (source = 'embedded'::text);



CREATE INDEX title_files_file ON public.title_files USING btree (media_file_id);



CREATE INDEX title_genres_genre ON public.title_genres USING btree (genre_id);



CREATE INDEX titles_added ON public.titles USING btree (kind, added_at);



CREATE INDEX titles_collection ON public.titles USING btree (collection_id) WHERE (collection_id IS NOT NULL);



CREATE UNIQUE INDEX titles_episode ON public.titles USING btree (parent_id, episode_number) WHERE (kind = 'episode'::text);



CREATE UNIQUE INDEX titles_match ON public.titles USING btree (library_id, kind, match_key, COALESCE((year)::integer, 0)) WHERE (match_key IS NOT NULL);



CREATE INDEX titles_metadata ON public.titles USING btree (metadata_status) WHERE (kind = ANY (ARRAY['movie'::text, 'show'::text]));



CREATE INDEX titles_parent ON public.titles USING btree (parent_id);



CREATE INDEX titles_search ON public.titles USING gin (public.pms_fold(search_name) public.gin_trgm_ops);



CREATE INDEX titles_search_original ON public.titles USING gin (public.pms_fold(original_name) public.gin_trgm_ops) WHERE (original_name IS NOT NULL);



CREATE UNIQUE INDEX titles_season ON public.titles USING btree (parent_id, season_number) WHERE (kind = 'season'::text);



CREATE INDEX titles_sort ON public.titles USING btree (kind, sort_name);



CREATE UNIQUE INDEX titles_tmdb ON public.titles USING btree (library_id, kind, tmdb_id) WHERE ((tmdb_id IS NOT NULL) AND (kind = ANY (ARRAY['movie'::text, 'show'::text])));



CREATE INDEX tracked_series_search ON public.tracked_series USING btree (search_name);



CREATE UNIQUE INDEX tracked_series_title ON public.tracked_series USING btree (title_id) WHERE (title_id IS NOT NULL);



CREATE INDEX watch_history_recent ON public.watch_history USING btree (profile_id, ended_at DESC, id DESC);



CREATE INDEX watch_history_title ON public.watch_history USING btree (title_id);



CREATE INDEX watch_history_viewing ON public.watch_history USING btree (profile_id, title_id, ended_at DESC);



CREATE INDEX watchlist_items_title ON public.watchlist_items USING btree (title_id);



ALTER TABLE ONLY public.account_folders
    ADD CONSTRAINT account_folders_user_id_fkey FOREIGN KEY (user_id) REFERENCES public.users(id) ON DELETE CASCADE;



ALTER TABLE ONLY public.ai_requests
    ADD CONSTRAINT ai_requests_provider_id_fkey FOREIGN KEY (provider_id) REFERENCES public.ai_providers(id) ON DELETE SET NULL;



ALTER TABLE ONLY public.ai_requests
    ADD CONSTRAINT ai_requests_source_id_fkey FOREIGN KEY (source_id) REFERENCES public.external_sources(id) ON DELETE SET NULL;



ALTER TABLE ONLY public.audit_events
    ADD CONSTRAINT audit_events_profile_id_fkey FOREIGN KEY (profile_id) REFERENCES public.profiles(id) ON DELETE SET NULL;



ALTER TABLE ONLY public.audit_events
    ADD CONSTRAINT audit_events_user_id_fkey FOREIGN KEY (user_id) REFERENCES public.users(id) ON DELETE SET NULL;



ALTER TABLE ONLY public.auth_groups_users
    ADD CONSTRAINT auth_groups_users_user_id_foreign FOREIGN KEY (user_id) REFERENCES public.users(id) ON DELETE CASCADE;



ALTER TABLE ONLY public.auth_identities
    ADD CONSTRAINT auth_identities_user_id_foreign FOREIGN KEY (user_id) REFERENCES public.users(id) ON DELETE CASCADE;



ALTER TABLE ONLY public.auth_permissions_users
    ADD CONSTRAINT auth_permissions_users_user_id_foreign FOREIGN KEY (user_id) REFERENCES public.users(id) ON DELETE CASCADE;



ALTER TABLE ONLY public.auth_remember_tokens
    ADD CONSTRAINT auth_remember_tokens_user_id_foreign FOREIGN KEY (user_id) REFERENCES public.users(id) ON DELETE CASCADE;



ALTER TABLE ONLY public.credits
    ADD CONSTRAINT credits_person_id_fkey FOREIGN KEY (person_id) REFERENCES public.people(id) ON DELETE CASCADE;



ALTER TABLE ONLY public.credits
    ADD CONSTRAINT credits_title_id_fkey FOREIGN KEY (title_id) REFERENCES public.titles(id) ON DELETE CASCADE;



ALTER TABLE ONLY public.download_tasks
    ADD CONSTRAINT download_tasks_approved_by_fkey FOREIGN KEY (approved_by) REFERENCES public.users(id) ON DELETE SET NULL;



ALTER TABLE ONLY public.download_tasks
    ADD CONSTRAINT download_tasks_external_item_id_fkey FOREIGN KEY (external_item_id) REFERENCES public.external_items(id) ON DELETE CASCADE;



ALTER TABLE ONLY public.download_tasks
    ADD CONSTRAINT download_tasks_source_id_fkey FOREIGN KEY (source_id) REFERENCES public.external_sources(id) ON DELETE CASCADE;



ALTER TABLE ONLY public.external_items
    ADD CONSTRAINT external_items_series FOREIGN KEY (series_id) REFERENCES public.tracked_series(id) ON DELETE SET NULL;



ALTER TABLE ONLY public.external_items
    ADD CONSTRAINT external_items_source_id_fkey FOREIGN KEY (source_id) REFERENCES public.external_sources(id) ON DELETE CASCADE;



ALTER TABLE ONLY public.external_sources
    ADD CONSTRAINT external_sources_ai_provider_id_fkey FOREIGN KEY (ai_provider_id) REFERENCES public.ai_providers(id) ON DELETE SET NULL;



ALTER TABLE ONLY public.external_sources
    ADD CONSTRAINT external_sources_authorized_by_fkey FOREIGN KEY (authorized_by) REFERENCES public.users(id) ON DELETE SET NULL;



ALTER TABLE ONLY public.external_sources
    ADD CONSTRAINT external_sources_terms_confirmed_by_fkey FOREIGN KEY (terms_confirmed_by) REFERENCES public.users(id) ON DELETE SET NULL;



ALTER TABLE ONLY public.extraction_rule_sets
    ADD CONSTRAINT extraction_rule_sets_ai_request FOREIGN KEY (ai_request_id) REFERENCES public.ai_requests(id) ON DELETE SET NULL;



ALTER TABLE ONLY public.extraction_rule_sets
    ADD CONSTRAINT extraction_rule_sets_approved_by_fkey FOREIGN KEY (approved_by) REFERENCES public.users(id) ON DELETE SET NULL;



ALTER TABLE ONLY public.extraction_rule_sets
    ADD CONSTRAINT extraction_rule_sets_source_id_fkey FOREIGN KEY (source_id) REFERENCES public.external_sources(id) ON DELETE CASCADE;



ALTER TABLE ONLY public.favorites
    ADD CONSTRAINT favorites_profile_id_fkey FOREIGN KEY (profile_id) REFERENCES public.profiles(id) ON DELETE CASCADE;



ALTER TABLE ONLY public.favorites
    ADD CONSTRAINT favorites_title_id_fkey FOREIGN KEY (title_id) REFERENCES public.titles(id) ON DELETE CASCADE;



ALTER TABLE ONLY public.images
    ADD CONSTRAINT images_collection_id_fkey FOREIGN KEY (collection_id) REFERENCES public.collections(id) ON DELETE CASCADE;



ALTER TABLE ONLY public.images
    ADD CONSTRAINT images_title_id_fkey FOREIGN KEY (title_id) REFERENCES public.titles(id) ON DELETE CASCADE;



ALTER TABLE ONLY public.libraries
    ADD CONSTRAINT libraries_owner_user_id_fkey FOREIGN KEY (owner_user_id) REFERENCES public.users(id) ON DELETE RESTRICT;



ALTER TABLE ONLY public.library_folders
    ADD CONSTRAINT library_folders_library_id_fkey FOREIGN KEY (library_id) REFERENCES public.libraries(id) ON DELETE CASCADE;



ALTER TABLE ONLY public.library_shares
    ADD CONSTRAINT library_shares_library_id_fkey FOREIGN KEY (library_id) REFERENCES public.libraries(id) ON DELETE CASCADE;



ALTER TABLE ONLY public.library_shares
    ADD CONSTRAINT library_shares_user_id_fkey FOREIGN KEY (user_id) REFERENCES public.users(id) ON DELETE CASCADE;



ALTER TABLE ONLY public.media_files
    ADD CONSTRAINT media_files_library_folder_id_fkey FOREIGN KEY (library_folder_id) REFERENCES public.library_folders(id) ON DELETE RESTRICT;



ALTER TABLE ONLY public.media_streams
    ADD CONSTRAINT media_streams_media_file_id_fkey FOREIGN KEY (media_file_id) REFERENCES public.media_files(id) ON DELETE CASCADE;



ALTER TABLE ONLY public.page_samples
    ADD CONSTRAINT page_samples_source_id_fkey FOREIGN KEY (source_id) REFERENCES public.external_sources(id) ON DELETE CASCADE;



ALTER TABLE ONLY public.playback_progress
    ADD CONSTRAINT playback_progress_media_file_id_fkey FOREIGN KEY (media_file_id) REFERENCES public.media_files(id) ON DELETE SET NULL;



ALTER TABLE ONLY public.playback_progress
    ADD CONSTRAINT playback_progress_profile_id_fkey FOREIGN KEY (profile_id) REFERENCES public.profiles(id) ON DELETE CASCADE;



ALTER TABLE ONLY public.playback_progress
    ADD CONSTRAINT playback_progress_title_id_fkey FOREIGN KEY (title_id) REFERENCES public.titles(id) ON DELETE CASCADE;



ALTER TABLE ONLY public.playback_sessions
    ADD CONSTRAINT playback_sessions_media_file_id_fkey FOREIGN KEY (media_file_id) REFERENCES public.media_files(id) ON DELETE CASCADE;



ALTER TABLE ONLY public.playback_sessions
    ADD CONSTRAINT playback_sessions_profile_id_fkey FOREIGN KEY (profile_id) REFERENCES public.profiles(id) ON DELETE CASCADE;



ALTER TABLE ONLY public.playback_sessions
    ADD CONSTRAINT playback_sessions_subtitle_id_fkey FOREIGN KEY (subtitle_id) REFERENCES public.subtitles(id) ON DELETE SET NULL;



ALTER TABLE ONLY public.playback_sessions
    ADD CONSTRAINT playback_sessions_user_id_fkey FOREIGN KEY (user_id) REFERENCES public.users(id) ON DELETE CASCADE;



ALTER TABLE ONLY public.profiles
    ADD CONSTRAINT profiles_user_id_fkey FOREIGN KEY (user_id) REFERENCES public.users(id) ON DELETE CASCADE;



ALTER TABLE ONLY public.scan_runs
    ADD CONSTRAINT scan_runs_library_id_fkey FOREIGN KEY (library_id) REFERENCES public.libraries(id) ON DELETE CASCADE;



ALTER TABLE ONLY public.series_follows
    ADD CONSTRAINT series_follows_profile_id_fkey FOREIGN KEY (profile_id) REFERENCES public.profiles(id) ON DELETE CASCADE;



ALTER TABLE ONLY public.series_follows
    ADD CONSTRAINT series_follows_series_id_fkey FOREIGN KEY (series_id) REFERENCES public.tracked_series(id) ON DELETE CASCADE;



ALTER TABLE ONLY public.source_scan_runs
    ADD CONSTRAINT source_scan_runs_rule_set_id_fkey FOREIGN KEY (rule_set_id) REFERENCES public.extraction_rule_sets(id) ON DELETE SET NULL;



ALTER TABLE ONLY public.source_scan_runs
    ADD CONSTRAINT source_scan_runs_source_id_fkey FOREIGN KEY (source_id) REFERENCES public.external_sources(id) ON DELETE CASCADE;



ALTER TABLE ONLY public.subtitle_downloads
    ADD CONSTRAINT subtitle_downloads_media_file_id_fkey FOREIGN KEY (media_file_id) REFERENCES public.media_files(id) ON DELETE CASCADE;



ALTER TABLE ONLY public.subtitle_downloads
    ADD CONSTRAINT subtitle_downloads_profile_id_fkey FOREIGN KEY (profile_id) REFERENCES public.profiles(id) ON DELETE SET NULL;



ALTER TABLE ONLY public.subtitle_downloads
    ADD CONSTRAINT subtitle_downloads_subtitle_id_fkey FOREIGN KEY (subtitle_id) REFERENCES public.subtitles(id) ON DELETE SET NULL;



ALTER TABLE ONLY public.subtitle_searches
    ADD CONSTRAINT subtitle_searches_media_file_id_fkey FOREIGN KEY (media_file_id) REFERENCES public.media_files(id) ON DELETE CASCADE;



ALTER TABLE ONLY public.subtitles
    ADD CONSTRAINT subtitles_media_file_id_fkey FOREIGN KEY (media_file_id) REFERENCES public.media_files(id) ON DELETE CASCADE;



ALTER TABLE ONLY public.title_files
    ADD CONSTRAINT title_files_media_file_id_fkey FOREIGN KEY (media_file_id) REFERENCES public.media_files(id) ON DELETE CASCADE;



ALTER TABLE ONLY public.title_files
    ADD CONSTRAINT title_files_title_id_fkey FOREIGN KEY (title_id) REFERENCES public.titles(id) ON DELETE CASCADE;



ALTER TABLE ONLY public.title_genres
    ADD CONSTRAINT title_genres_genre_id_fkey FOREIGN KEY (genre_id) REFERENCES public.genres(id) ON DELETE CASCADE;



ALTER TABLE ONLY public.title_genres
    ADD CONSTRAINT title_genres_title_id_fkey FOREIGN KEY (title_id) REFERENCES public.titles(id) ON DELETE CASCADE;



ALTER TABLE ONLY public.title_matches
    ADD CONSTRAINT title_matches_title_id_fkey FOREIGN KEY (title_id) REFERENCES public.titles(id) ON DELETE CASCADE;



ALTER TABLE ONLY public.titles
    ADD CONSTRAINT titles_collection_id_fkey FOREIGN KEY (collection_id) REFERENCES public.collections(id) ON DELETE SET NULL;



ALTER TABLE ONLY public.titles
    ADD CONSTRAINT titles_library_id_fkey FOREIGN KEY (library_id) REFERENCES public.libraries(id) ON DELETE CASCADE;



ALTER TABLE ONLY public.titles
    ADD CONSTRAINT titles_parent_id_fkey FOREIGN KEY (parent_id) REFERENCES public.titles(id) ON DELETE CASCADE;



ALTER TABLE ONLY public.tracked_episodes
    ADD CONSTRAINT tracked_episodes_series_id_fkey FOREIGN KEY (series_id) REFERENCES public.tracked_series(id) ON DELETE CASCADE;



ALTER TABLE ONLY public.tracked_episodes
    ADD CONSTRAINT tracked_episodes_title_id_fkey FOREIGN KEY (title_id) REFERENCES public.titles(id) ON DELETE SET NULL;



ALTER TABLE ONLY public.tracked_series
    ADD CONSTRAINT tracked_series_title_id_fkey FOREIGN KEY (title_id) REFERENCES public.titles(id) ON DELETE SET NULL;



ALTER TABLE ONLY public.watch_history
    ADD CONSTRAINT watch_history_profile_id_fkey FOREIGN KEY (profile_id) REFERENCES public.profiles(id) ON DELETE CASCADE;



ALTER TABLE ONLY public.watch_history
    ADD CONSTRAINT watch_history_title_id_fkey FOREIGN KEY (title_id) REFERENCES public.titles(id) ON DELETE CASCADE;



ALTER TABLE ONLY public.watchlist_items
    ADD CONSTRAINT watchlist_items_profile_id_fkey FOREIGN KEY (profile_id) REFERENCES public.profiles(id) ON DELETE CASCADE;



ALTER TABLE ONLY public.watchlist_items
    ADD CONSTRAINT watchlist_items_title_id_fkey FOREIGN KEY (title_id) REFERENCES public.titles(id) ON DELETE CASCADE;









INSERT INTO public.migrations VALUES (1, '2020-12-28-223112', 'CodeIgniter\Shield\Database\Migrations\CreateAuthTables', 'default', 'CodeIgniter\Shield', 1796409021, 1);
INSERT INTO public.migrations VALUES (2, '2021-07-04-041948', 'CodeIgniter\Settings\Database\Migrations\CreateSettingsTable', 'default', 'CodeIgniter\Settings', 1796409021, 1);
INSERT INTO public.migrations VALUES (3, '2021-11-14-143905', 'CodeIgniter\Settings\Database\Migrations\AddContextColumn', 'default', 'CodeIgniter\Settings', 1796409021, 1);
INSERT INTO public.migrations VALUES (4, '2026-07-20-181246', 'CodeIgniter\Settings\Database\Migrations\ConvertSqlsrvValueColumn', 'default', 'CodeIgniter\Settings', 1796409021, 1);
INSERT INTO public.migrations VALUES (5, '2026-12-04-000001', 'Modules\Playback\Database\Migrations\CreatePlaybackSessions', 'default', 'Modules\Playback', 1796409021, 1);
INSERT INTO public.migrations VALUES (6, '2026-12-04-000002', 'Modules\Playback\Database\Migrations\AddHlsColumnsToPlaybackSessions', 'default', 'Modules\Playback', 1796409021, 1);
INSERT INTO public.migrations VALUES (7, '2026-12-04-100000', 'Modules\Jobs\Database\Migrations\CreateJobs', 'default', 'Modules\Jobs', 1796409021, 1);
INSERT INTO public.migrations VALUES (8, '2026-12-04-100001', 'Modules\Identity\Database\Migrations\CreateSessions', 'default', 'Modules\Identity', 1796409021, 1);
INSERT INTO public.migrations VALUES (9, '2026-12-04-100002', 'Modules\Identity\Database\Migrations\CreateProfiles', 'default', 'Modules\Identity', 1796409021, 1);
INSERT INTO public.migrations VALUES (10, '2026-12-04-100003', 'Modules\Identity\Database\Migrations\CreateAuditEvents', 'default', 'Modules\Identity', 1796409021, 1);
INSERT INTO public.migrations VALUES (11, '2026-12-05-100000', 'Modules\Library\Database\Migrations\CreateLibraryTables', 'default', 'Modules\Library', 1796489880, 2);
INSERT INTO public.migrations VALUES (12, '2026-12-05-110000', 'Modules\Library\Database\Migrations\AddLibraryOwnership', 'default', 'Modules\Library', 1796494708, 3);
INSERT INTO public.migrations VALUES (13, '2026-12-05-120000', 'Modules\Catalog\Database\Migrations\CreateCatalogTables', 'default', 'Modules\Catalog', 1796504485, 4);
INSERT INTO public.migrations VALUES (14, '2026-12-05-130000', 'Modules\Playback\Database\Migrations\AddOwnershipToPlaybackSessions', 'default', 'Modules\Playback', 1796504485, 4);
INSERT INTO public.migrations VALUES (15, '2026-12-05-140000', 'Modules\Activity\Database\Migrations\CreateActivityTables', 'default', 'Modules\Activity', 1796628857, 5);
INSERT INTO public.migrations VALUES (16, '2026-12-05-140000', 'Modules\Catalog\Database\Migrations\AddTitleMetadata', 'default', 'Modules\Catalog', 1796628857, 5);
INSERT INTO public.migrations VALUES (17, '2026-12-05-150000', 'Modules\Metadata\Database\Migrations\CreateMetadataTables', 'default', 'Modules\Metadata', 1796628857, 5);
INSERT INTO public.migrations VALUES (18, '2026-12-05-160000', 'Modules\Admin\Database\Migrations\CreateHealthReports', 'default', 'Modules\Admin', 1796628857, 5);
INSERT INTO public.migrations VALUES (19, '2026-12-06-100000', 'Modules\Catalog\Database\Migrations\AddTitleSearch', 'default', 'Modules\Catalog', 1796628857, 5);
INSERT INTO public.migrations VALUES (20, '2026-12-06-110000', 'Modules\Metadata\Database\Migrations\AddPeopleSearch', 'default', 'Modules\Metadata', 1796628857, 5);
INSERT INTO public.migrations VALUES (21, '2026-12-06-120000', 'Modules\Activity\Database\Migrations\CreateProfileLists', 'default', 'Modules\Activity', 1796628857, 5);
INSERT INTO public.migrations VALUES (22, '2026-12-07-100000', 'Modules\Jobs\Database\Migrations\AddJobNote', 'default', 'Modules\Jobs', 1796632729, 6);
INSERT INTO public.migrations VALUES (23, '2026-12-07-110000', 'Modules\Subtitles\Database\Migrations\CreateSubtitleSearch', 'default', 'Modules\Subtitles', 1796638973, 7);
INSERT INTO public.migrations VALUES (24, '2026-12-08-100000', 'Modules\Catalog\Database\Migrations\CreateCollections', 'default', 'Modules\Catalog', 1796638973, 7);
INSERT INTO public.migrations VALUES (25, '2026-12-08-100100', 'Modules\Metadata\Database\Migrations\AddCollectionImages', 'default', 'Modules\Metadata', 1796638973, 7);
INSERT INTO public.migrations VALUES (26, '2026-12-09-100000', 'Modules\Sources\Database\Migrations\CreateSources', 'default', 'Modules\Sources', 1796765239, 8);
INSERT INTO public.migrations VALUES (27, '2026-12-09-110000', 'Modules\Sources\Database\Migrations\CreateExtractionRules', 'default', 'Modules\Sources', 1796765239, 8);
INSERT INTO public.migrations VALUES (28, '2026-12-09-120000', 'Modules\Sources\Database\Migrations\CreateAiTables', 'default', 'Modules\Sources', 1796765239, 8);
INSERT INTO public.migrations VALUES (29, '2026-12-10-100000', 'Modules\Sources\Database\Migrations\AddSourceScheduling', 'default', 'Modules\Sources', 1796765239, 8);
INSERT INTO public.migrations VALUES (30, '2026-12-11-100000', 'Modules\Sources\Database\Migrations\CreateTracking', 'default', 'Modules\Sources', 1796765239, 8);
INSERT INTO public.migrations VALUES (31, '2026-12-12-100000', 'Modules\Sources\Database\Migrations\CreateDownloads', 'default', 'Modules\Sources', 1796765239, 8);



SELECT pg_catalog.setval('public.migrations_id_seq', 31, true);




