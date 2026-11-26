-- The test suite uses a separate database so RefreshDatabase never touches kb.
CREATE DATABASE kb_test OWNER kb;
\connect kb_test
CREATE EXTENSION IF NOT EXISTS vector;
