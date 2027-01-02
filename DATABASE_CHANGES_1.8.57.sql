-- v1.8.57: additive reward-delivery status and audit history.
-- Rehearse on staging after verifying a restorable backup. Select the intended
-- database first. users and award_rewards must already be InnoDB with matching
-- INT UNSIGNED primary keys; earlier migrations remain prerequisites.
-- MySQL DDL autocommits. IF NOT EXISTS does not repair an incompatible table;
-- inspect existing tables, indexes and foreign keys before continuing.
-- No member points, commissions, wallet balances or payouts are changed.

CREATE TABLE IF NOT EXISTS reward_delivery_events (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id INT UNSIGNED NOT NULL,
    reward_id INT UNSIGNED NOT NULL,
    status ENUM('not_delivered','delivered') NOT NULL,
    member_username VARCHAR(20) NOT NULL,
    member_name VARCHAR(120) NOT NULL,
    reward_title VARCHAR(180) NOT NULL,
    required_points INT UNSIGNED NOT NULL,
    member_points INT UNSIGNED NOT NULL,
    admin_id INT UNSIGNED NOT NULL,
    admin_username VARCHAR(60) NOT NULL,
    admin_name VARCHAR(120) NOT NULL,
    created_at DATETIME NOT NULL,
    UNIQUE KEY uq_reward_event_pair (user_id, reward_id, id),
    INDEX idx_reward_event_reward (reward_id, id),
    CONSTRAINT fk_reward_event_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE RESTRICT,
    CONSTRAINT fk_reward_event_reward FOREIGN KEY (reward_id) REFERENCES award_rewards (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS reward_delivery_status (
    user_id INT UNSIGNED NOT NULL,
    reward_id INT UNSIGNED NOT NULL,
    status ENUM('not_delivered','delivered') NOT NULL,
    updated_by INT UNSIGNED NOT NULL,
    updated_at DATETIME NOT NULL,
    last_event_id BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (user_id, reward_id),
    INDEX idx_reward_delivery_reward (reward_id, status),
    UNIQUE KEY uq_reward_delivery_last_event (last_event_id),
    CONSTRAINT fk_reward_status_event FOREIGN KEY (user_id, reward_id, last_event_id)
        REFERENCES reward_delivery_events (user_id, reward_id, id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
