
CREATE DATABASE IF NOT EXISTS ai_study_assistant
  CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE ai_study_assistant;

CREATE TABLE IF NOT EXISTS Users (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  name        VARCHAR(100) NOT NULL,
  email       VARCHAR(190) NOT NULL UNIQUE,
  password    VARCHAR(255) NOT NULL COMMENT 'bcrypt-хеш (password_hash)',
  created_at  TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB CHARACTER SET utf8mb4;

CREATE TABLE IF NOT EXISTS study_materials (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  user_id     INT NOT NULL,
  name        VARCHAR(255) NOT NULL,
  content     LONGTEXT NOT NULL,
  pages       INT NOT NULL DEFAULT 0,
  created_at  TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  INDEX (user_id),
  FOREIGN KEY (user_id) REFERENCES Users(id) ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET utf8mb4;

CREATE TABLE IF NOT EXISTS collections (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  user_id     INT NOT NULL,
  name        VARCHAR(120) NOT NULL,
  created_at  TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  INDEX (user_id),
  FOREIGN KEY (user_id) REFERENCES Users(id) ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET utf8mb4;

CREATE TABLE IF NOT EXISTS flashcards (
  id             INT AUTO_INCREMENT PRIMARY KEY,
  collection_id  INT NOT NULL,
  topic          VARCHAR(255) NOT NULL DEFAULT '',
  front          TEXT NOT NULL,
  back           TEXT NOT NULL,
  hint           TEXT NULL,
  emoji          VARCHAR(32) NULL,
  mnemonic       TEXT NULL,
  image_query    VARCHAR(120) NULL,
  anim_query     VARCHAR(120) NULL,
  FOREIGN KEY (collection_id) REFERENCES collections(id) ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET utf8mb4;

CREATE TABLE IF NOT EXISTS quiz_results (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  user_id     INT NOT NULL,
  topic       VARCHAR(255) NULL,
  correct     INT NOT NULL,
  total       INT NOT NULL,
  created_at  TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  INDEX (user_id),
  FOREIGN KEY (user_id) REFERENCES Users(id) ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET utf8mb4;

CREATE TABLE IF NOT EXISTS ratings (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  user_id     INT NULL,
  is_guest    TINYINT(1) NOT NULL DEFAULT 0,
  stars       TINYINT NOT NULL,
  comment     VARCHAR(500) NOT NULL DEFAULT '',
  created_at  TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_user (user_id),
  FOREIGN KEY (user_id) REFERENCES Users(id) ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET utf8mb4;

CREATE TABLE IF NOT EXISTS guest_usage (
  ip_hash  CHAR(64) NOT NULL,
  day      DATE NOT NULL,
  cnt      INT NOT NULL DEFAULT 0,
  PRIMARY KEY (ip_hash, day)
) ENGINE=InnoDB CHARACTER SET utf8mb4;

CREATE TABLE IF NOT EXISTS guest_feedback (
  ip_hash  CHAR(64) NOT NULL,
  day      DATE NOT NULL,
  cnt      INT NOT NULL DEFAULT 0,
  PRIMARY KEY (ip_hash, day)
) ENGINE=InnoDB CHARACTER SET utf8mb4;

CREATE TABLE IF NOT EXISTS study_history (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  user_id     INT NOT NULL,
  mode        VARCHAR(16) NOT NULL,
  title       VARCHAR(255) NOT NULL,
  level       VARCHAR(16) NOT NULL DEFAULT 'medium',
  content     MEDIUMTEXT NOT NULL,
  created_at  TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  INDEX (user_id, id),
  FOREIGN KEY (user_id) REFERENCES Users(id) ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET utf8mb4;

CREATE TABLE IF NOT EXISTS study_plans (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  user_id     INT NOT NULL,
  title       VARCHAR(255) NOT NULL,
  level       VARCHAR(16) NOT NULL DEFAULT 'medium',
  created_at  TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  INDEX (user_id),
  FOREIGN KEY (user_id) REFERENCES Users(id) ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET utf8mb4;

CREATE TABLE IF NOT EXISTS plan_tasks (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  plan_id     INT NOT NULL,
  day         INT NOT NULL,
  focus       VARCHAR(255) NOT NULL DEFAULT '',
  topic       VARCHAR(120) NOT NULL,
  title       VARCHAR(255) NOT NULL,
  task        TEXT NOT NULL,
  status      VARCHAR(10) NOT NULL DEFAULT 'todo',
  score       INT NULL,
  attempts    INT NOT NULL DEFAULT 0,
  answer      TEXT NULL,
  feedback    TEXT NULL,
  updated_at  TIMESTAMP NULL,
  INDEX (plan_id),
  FOREIGN KEY (plan_id) REFERENCES study_plans(id) ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET utf8mb4;
