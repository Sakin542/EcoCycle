-- Runs once, on the first start with an empty data volume.
-- The automated test suite uses its own database so tests never touch dev data.
CREATE DATABASE IF NOT EXISTS ecocycle_testing CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
