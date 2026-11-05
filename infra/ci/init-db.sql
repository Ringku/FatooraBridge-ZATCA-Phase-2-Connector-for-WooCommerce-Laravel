-- CI database roles and databases (same layout as docs/development/local-setup.md, option B).
-- Throwaway CI passwords only; never reuse outside the CI service container.
CREATE ROLE fatoorabridge LOGIN PASSWORD 'fatoorabridge' NOSUPERUSER NOBYPASSRLS CREATEROLE;
CREATE ROLE fatoorabridge_app LOGIN PASSWORD 'fatoorabridge_app' NOSUPERUSER NOBYPASSRLS;
GRANT fatoorabridge_app TO fatoorabridge;
CREATE DATABASE fatoorabridge OWNER fatoorabridge;
CREATE DATABASE fatoorabridge_test OWNER fatoorabridge;

\connect fatoorabridge
REVOKE ALL ON SCHEMA public FROM PUBLIC;
ALTER SCHEMA public OWNER TO fatoorabridge;
GRANT USAGE ON SCHEMA public TO fatoorabridge_app;

\connect fatoorabridge_test
REVOKE ALL ON SCHEMA public FROM PUBLIC;
ALTER SCHEMA public OWNER TO fatoorabridge;
GRANT USAGE ON SCHEMA public TO fatoorabridge_app;
