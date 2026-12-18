-- WriteZone verified live schema reference
-- Generated from the live database using PDO SHOW CREATE TABLE.
-- READ-ONLY REFERENCE. This file is not a migration.
-- Generated: 2026-12-18T04:56:42+00:00 from environment=test host=127.0.0.1 port=3306 database=wz_test_rsnap29a credentials=present
-- Deterministic: AUTO_INCREMENT counters stripped; tables ordered by name.

/* ==================================================
   TABLE: account_lifecycle_audit
   ================================================== */
CREATE TABLE `account_lifecycle_audit` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `event` varchar(60) NOT NULL,
  `actor_id` bigint(20) unsigned DEFAULT NULL,
  `reason` varchar(255) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_account_lifecycle_user` (`user_id`),
  KEY `idx_account_lifecycle_event` (`event`),
  KEY `fk_account_lifecycle_actor` (`actor_id`),
  CONSTRAINT `fk_account_lifecycle_actor` FOREIGN KEY (`actor_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_account_lifecycle_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

/* ==================================================
   TABLE: answers
   ================================================== */
CREATE TABLE `answers` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `question_id` bigint(20) unsigned NOT NULL,
  `author_id` bigint(20) unsigned NOT NULL,
  `body` text NOT NULL,
  `status` enum('visible','removed') NOT NULL DEFAULT 'visible',
  `created_at` timestamp NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_answers_question` (`question_id`),
  KEY `idx_answers_author` (`author_id`),
  CONSTRAINT `fk_answers_author` FOREIGN KEY (`author_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_answers_question` FOREIGN KEY (`question_id`) REFERENCES `questions` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

/* ==================================================
   TABLE: authorization_audit_log
   ================================================== */
CREATE TABLE `authorization_audit_log` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned DEFAULT NULL,
  `action` varchar(100) NOT NULL,
  `resource_type` varchar(100) DEFAULT NULL,
  `resource_id` bigint(20) unsigned DEFAULT NULL,
  `scope_type` enum('platform','organization','department') DEFAULT NULL,
  `scope_id` bigint(20) unsigned DEFAULT NULL,
  `decision` enum('allow','deny') NOT NULL,
  `metadata_json` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`metadata_json`)),
  `ip_address` varchar(45) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_auth_audit_user` (`user_id`),
  KEY `idx_auth_audit_action` (`action`),
  KEY `idx_auth_audit_created` (`created_at`),
  CONSTRAINT `fk_auth_audit_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

/* ==================================================
   TABLE: bookmarks
   ================================================== */
CREATE TABLE `bookmarks` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `writ_id` bigint(20) unsigned NOT NULL,
  `created_at` timestamp NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_bookmark` (`user_id`,`writ_id`),
  KEY `idx_bookmarks_user` (`user_id`),
  KEY `idx_bookmarks_writ` (`writ_id`),
  CONSTRAINT `fk_bookmarks_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_bookmarks_writ` FOREIGN KEY (`writ_id`) REFERENCES `writs` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

/* ==================================================
   TABLE: comment_votes
   ================================================== */
CREATE TABLE `comment_votes` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `comment_id` bigint(20) unsigned NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `vote` tinyint(4) NOT NULL,
  `created_at` timestamp NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_comment_user` (`comment_id`,`user_id`),
  KEY `idx_comment_votes_comment` (`comment_id`),
  KEY `fk_comment_votes_user` (`user_id`),
  CONSTRAINT `fk_comment_votes_comment` FOREIGN KEY (`comment_id`) REFERENCES `comments` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_comment_votes_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `chk_comment_vote` CHECK (`vote` in (-1,1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

/* ==================================================
   TABLE: comments
   ================================================== */
CREATE TABLE `comments` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `writ_id` bigint(20) unsigned NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `parent_id` bigint(20) unsigned DEFAULT NULL,
  `content` text NOT NULL,
  `created_at` timestamp NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_comments_writ` (`writ_id`),
  KEY `idx_comments_parent` (`parent_id`),
  KEY `idx_comments_user` (`user_id`),
  CONSTRAINT `fk_comments_parent` FOREIGN KEY (`parent_id`) REFERENCES `comments` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_comments_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_comments_writ` FOREIGN KEY (`writ_id`) REFERENCES `writs` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

/* ==================================================
   TABLE: communities
   ================================================== */
CREATE TABLE `communities` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `public_id` char(10) NOT NULL,
  `owner_id` bigint(20) unsigned NOT NULL,
  `name` varchar(120) NOT NULL,
  `slug` varchar(140) NOT NULL,
  `description` text DEFAULT NULL,
  `visibility` enum('public','private') NOT NULL DEFAULT 'public',
  `member_count` int(10) unsigned NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `topic` varchar(120) DEFAULT NULL,
  `rules` text DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_communities_public_id` (`public_id`),
  UNIQUE KEY `uniq_communities_slug` (`slug`),
  KEY `idx_communities_owner` (`owner_id`),
  KEY `idx_communities_visibility` (`visibility`),
  CONSTRAINT `fk_communities_owner` FOREIGN KEY (`owner_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

/* ==================================================
   TABLE: community_members
   ================================================== */
CREATE TABLE `community_members` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `community_id` bigint(20) unsigned NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `role` enum('owner','admin','moderator','member') NOT NULL DEFAULT 'member',
  `status` enum('requested','invited','active','declined','left') NOT NULL DEFAULT 'active',
  `created_at` timestamp NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `decline_reason` varchar(40) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_community_member` (`community_id`,`user_id`),
  KEY `idx_community_members_user` (`user_id`),
  CONSTRAINT `fk_community_members_community` FOREIGN KEY (`community_id`) REFERENCES `communities` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_community_members_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

/* ==================================================
   TABLE: discussion_replies
   ================================================== */
CREATE TABLE `discussion_replies` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `discussion_id` bigint(20) unsigned NOT NULL,
  `parent_id` bigint(20) unsigned DEFAULT NULL,
  `author_id` bigint(20) unsigned NOT NULL,
  `body` text NOT NULL,
  `depth` tinyint(3) unsigned NOT NULL DEFAULT 0,
  `status` enum('visible','removed') NOT NULL DEFAULT 'visible',
  `created_at` timestamp NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_discussion_reply_parent` (`discussion_id`,`parent_id`,`author_id`,`body`(180)),
  KEY `idx_discussion_replies_parent` (`parent_id`),
  KEY `idx_discussion_replies_author` (`author_id`),
  CONSTRAINT `fk_discussion_replies_author` FOREIGN KEY (`author_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_discussion_replies_discussion` FOREIGN KEY (`discussion_id`) REFERENCES `discussions` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_discussion_replies_parent` FOREIGN KEY (`parent_id`) REFERENCES `discussion_replies` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

/* ==================================================
   TABLE: discussions
   ================================================== */
CREATE TABLE `discussions` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `public_id` char(10) NOT NULL,
  `author_id` bigint(20) unsigned NOT NULL,
  `community_id` bigint(20) unsigned DEFAULT NULL,
  `writ_id` bigint(20) unsigned DEFAULT NULL,
  `title` varchar(200) NOT NULL,
  `body` text NOT NULL,
  `visibility` enum('public','community','private') NOT NULL DEFAULT 'public',
  `status` enum('open','archived','removed') NOT NULL DEFAULT 'open',
  `reply_count` int(10) unsigned NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_discussions_public_id` (`public_id`),
  KEY `idx_discussions_author` (`author_id`),
  KEY `idx_discussions_community` (`community_id`),
  KEY `idx_discussions_writ` (`writ_id`),
  KEY `idx_discussions_visibility` (`visibility`),
  KEY `idx_discussions_reply_count` (`reply_count`),
  CONSTRAINT `fk_discussions_author` FOREIGN KEY (`author_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_discussions_community` FOREIGN KEY (`community_id`) REFERENCES `communities` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_discussions_writ` FOREIGN KEY (`writ_id`) REFERENCES `writs` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

/* ==================================================
   TABLE: domain_events
   ================================================== */
CREATE TABLE `domain_events` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `event_id` char(26) NOT NULL,
  `name` varchar(80) NOT NULL,
  `actor_id` bigint(20) unsigned DEFAULT NULL,
  `recipient_id` bigint(20) unsigned DEFAULT NULL,
  `subject_type` varchar(60) NOT NULL,
  `subject_id` bigint(20) unsigned NOT NULL,
  `payload` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`payload`)),
  `dedupe_key` varchar(255) NOT NULL,
  `occurred_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `processed_at` timestamp NULL DEFAULT NULL,
  `status` enum('pending','processing','processed','failed') NOT NULL DEFAULT 'pending',
  `attempts` tinyint(3) unsigned NOT NULL DEFAULT 0,
  `last_error` varchar(255) DEFAULT NULL,
  `claimed_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_domain_events_event_id` (`event_id`),
  UNIQUE KEY `uniq_domain_events_dedupe` (`dedupe_key`),
  KEY `idx_domain_events_name` (`name`),
  KEY `idx_domain_events_recipient` (`recipient_id`),
  KEY `idx_domain_events_subject` (`subject_type`,`subject_id`),
  KEY `idx_domain_events_status` (`status`),
  KEY `fk_domain_events_actor` (`actor_id`),
  KEY `idx_domain_events_claim` (`status`,`claimed_at`),
  CONSTRAINT `fk_domain_events_actor` FOREIGN KEY (`actor_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_domain_events_recipient` FOREIGN KEY (`recipient_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

/* ==================================================
   TABLE: feature_switch_audit
   ================================================== */
CREATE TABLE `feature_switch_audit` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `switch_key` varchar(80) NOT NULL,
  `previous_value` tinyint(1) DEFAULT NULL,
  `new_value` tinyint(1) NOT NULL,
  `actor_id` bigint(20) unsigned DEFAULT NULL,
  `reason` varchar(255) NOT NULL,
  `environment` varchar(32) NOT NULL,
  `task_reference` varchar(64) DEFAULT NULL,
  `incident_reference` varchar(64) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_feature_switch_audit_key` (`switch_key`,`id`),
  KEY `idx_feature_switch_audit_actor` (`actor_id`),
  KEY `idx_feature_switch_audit_incident` (`incident_reference`),
  CONSTRAINT `fk_feature_switch_audit_user` FOREIGN KEY (`actor_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

/* ==================================================
   TABLE: feature_switch_state
   ================================================== */
CREATE TABLE `feature_switch_state` (
  `switch_key` varchar(80) NOT NULL,
  `environment` varchar(32) NOT NULL,
  `enabled` tinyint(1) NOT NULL,
  `updated_by` bigint(20) unsigned DEFAULT NULL,
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`switch_key`,`environment`),
  KEY `idx_feature_switch_state_environment` (`environment`),
  KEY `fk_feature_switch_state_user` (`updated_by`),
  CONSTRAINT `fk_feature_switch_state_user` FOREIGN KEY (`updated_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

/* ==================================================
   TABLE: follows
   ================================================== */
CREATE TABLE `follows` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `follower_id` bigint(20) unsigned NOT NULL,
  `following_id` bigint(20) unsigned NOT NULL,
  `created_at` timestamp NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_follow` (`follower_id`,`following_id`),
  KEY `idx_follower` (`follower_id`),
  KEY `idx_following` (`following_id`),
  CONSTRAINT `fk_follows_follower` FOREIGN KEY (`follower_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_follows_following` FOREIGN KEY (`following_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

/* ==================================================
   TABLE: knowledge_edges
   ================================================== */
CREATE TABLE `knowledge_edges` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `from_type` varchar(40) NOT NULL,
  `from_id` bigint(20) unsigned NOT NULL,
  `to_type` varchar(40) NOT NULL,
  `to_id` bigint(20) unsigned NOT NULL,
  `relation` varchar(40) NOT NULL,
  `created_by` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_knowledge_edge` (`from_type`,`from_id`,`to_type`,`to_id`,`relation`),
  KEY `idx_knowledge_edge_from` (`from_type`,`from_id`,`relation`),
  KEY `idx_knowledge_edge_to` (`to_type`,`to_id`,`relation`),
  KEY `fk_knowledge_edge_created_by` (`created_by`),
  CONSTRAINT `fk_knowledge_edge_created_by` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `chk_knowledge_edge_relation` CHECK (`relation` in ('cites','related','shared_hashtag'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

/* ==================================================
   TABLE: migrations
   ================================================== */
CREATE TABLE `migrations` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `migration` varchar(255) NOT NULL,
  `created_at` timestamp NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `migration` (`migration`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

/* ==================================================
   TABLE: moderated_subjects
   ================================================== */
CREATE TABLE `moderated_subjects` (
  `subject_type` varchar(40) NOT NULL,
  `subject_id` bigint(20) unsigned NOT NULL,
  `restricted` tinyint(1) NOT NULL DEFAULT 0,
  `restricted_by` bigint(20) unsigned DEFAULT NULL,
  `restricted_at` timestamp NULL DEFAULT NULL,
  `restriction_reason` varchar(255) DEFAULT NULL,
  PRIMARY KEY (`subject_type`,`subject_id`),
  KEY `fk_moderated_subject_moderator` (`restricted_by`),
  CONSTRAINT `fk_moderated_subject_moderator` FOREIGN KEY (`restricted_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

/* ==================================================
   TABLE: moderation_actions
   ================================================== */
CREATE TABLE `moderation_actions` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `subject_type` varchar(40) NOT NULL,
  `subject_id` bigint(20) unsigned NOT NULL,
  `moderator_id` bigint(20) unsigned NOT NULL,
  `action` varchar(40) NOT NULL,
  `reason` varchar(255) NOT NULL,
  `report_id` bigint(20) unsigned DEFAULT NULL,
  `related_report_ids` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`related_report_ids`)),
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_moderation_actions_subject` (`subject_type`,`subject_id`,`id`),
  KEY `idx_moderation_actions_moderator` (`moderator_id`),
  KEY `idx_moderation_actions_report` (`report_id`),
  CONSTRAINT `fk_moderation_actions_moderator` FOREIGN KEY (`moderator_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_moderation_actions_report` FOREIGN KEY (`report_id`) REFERENCES `reports` (`id`) ON DELETE SET NULL,
  CONSTRAINT `chk_moderation_actions_action` CHECK (`action` in ('restrict','restore','dismiss','escalate'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

/* ==================================================
   TABLE: notification_preferences
   ================================================== */
CREATE TABLE `notification_preferences` (
  `user_id` bigint(20) unsigned NOT NULL,
  `type` varchar(50) NOT NULL,
  `enabled` tinyint(1) NOT NULL DEFAULT 1,
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`user_id`,`type`),
  KEY `idx_notification_preferences_type` (`type`),
  CONSTRAINT `fk_notification_preferences_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

/* ==================================================
   TABLE: notifications
   ================================================== */
CREATE TABLE `notifications` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `actor_id` bigint(20) unsigned DEFAULT NULL,
  `type` varchar(50) NOT NULL,
  `reference_type` varchar(60) DEFAULT NULL,
  `reference_id` bigint(20) unsigned DEFAULT NULL,
  `data` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`data`)),
  `dedupe_key` varchar(255) DEFAULT NULL,
  `is_read` tinyint(1) NOT NULL DEFAULT 0,
  `read_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_notifications_dedupe` (`dedupe_key`),
  KEY `idx_notifications_user` (`user_id`,`is_read`,`created_at`),
  KEY `idx_notifications_actor` (`actor_id`),
  KEY `idx_notifications_unread` (`user_id`,`read_at`,`created_at`),
  CONSTRAINT `fk_notifications_actor` FOREIGN KEY (`actor_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_notifications_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

/* ==================================================
   TABLE: password_reset_tokens
   ================================================== */
CREATE TABLE `password_reset_tokens` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `token_hash` char(64) NOT NULL,
  `expires_at` timestamp NOT NULL,
  `used_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_password_reset_token` (`token_hash`),
  KEY `idx_password_reset_user` (`user_id`),
  CONSTRAINT `fk_password_reset_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

/* ==================================================
   TABLE: permissions
   ================================================== */
CREATE TABLE `permissions` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `slug` varchar(100) NOT NULL,
  `name` varchar(150) NOT NULL,
  `description` varchar(255) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `slug` (`slug`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

/* ==================================================
   TABLE: question_followers
   ================================================== */
CREATE TABLE `question_followers` (
  `question_id` bigint(20) unsigned NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `created_at` timestamp NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`question_id`,`user_id`),
  KEY `fk_question_followers_user` (`user_id`),
  CONSTRAINT `fk_question_followers_question` FOREIGN KEY (`question_id`) REFERENCES `questions` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_question_followers_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

/* ==================================================
   TABLE: questions
   ================================================== */
CREATE TABLE `questions` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `public_id` char(10) NOT NULL,
  `author_id` bigint(20) unsigned NOT NULL,
  `community_id` bigint(20) unsigned DEFAULT NULL,
  `writ_id` bigint(20) unsigned DEFAULT NULL,
  `title` varchar(200) NOT NULL,
  `body` text NOT NULL,
  `topic` varchar(120) DEFAULT NULL,
  `visibility` enum('public','community','private') NOT NULL DEFAULT 'public',
  `status` enum('open','closed','archived','removed') NOT NULL DEFAULT 'open',
  `answer_count` int(10) unsigned NOT NULL DEFAULT 0,
  `accepted_answer_id` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_questions_public_id` (`public_id`),
  KEY `idx_questions_author` (`author_id`),
  KEY `idx_questions_topic` (`topic`),
  KEY `idx_questions_visibility` (`visibility`),
  KEY `fk_questions_community` (`community_id`),
  KEY `fk_questions_writ` (`writ_id`),
  CONSTRAINT `fk_questions_author` FOREIGN KEY (`author_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_questions_community` FOREIGN KEY (`community_id`) REFERENCES `communities` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_questions_writ` FOREIGN KEY (`writ_id`) REFERENCES `writs` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

/* ==================================================
   TABLE: reactions
   ================================================== */
CREATE TABLE `reactions` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `subject_type` varchar(40) NOT NULL,
  `subject_id` bigint(20) unsigned NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `kind` varchar(40) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_reactions_subject_user` (`subject_type`,`subject_id`,`user_id`),
  KEY `idx_reactions_subject` (`subject_type`,`subject_id`,`kind`),
  KEY `idx_reactions_user` (`user_id`),
  CONSTRAINT `fk_reactions_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `chk_reactions_kind` CHECK (`kind` in ('like','celebrate','curious'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

/* ==================================================
   TABLE: reports
   ================================================== */
CREATE TABLE `reports` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `subject_type` varchar(40) NOT NULL,
  `subject_id` bigint(20) unsigned NOT NULL,
  `reporter_id` bigint(20) unsigned NOT NULL,
  `reason` varchar(40) NOT NULL,
  `detail` varchar(1000) DEFAULT NULL,
  `status` enum('open','actioned','dismissed') NOT NULL DEFAULT 'open',
  `handled_by` bigint(20) unsigned DEFAULT NULL,
  `handled_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_reports_reporter` (`subject_type`,`subject_id`,`reporter_id`,`reason`),
  KEY `idx_reports_subject` (`subject_type`,`subject_id`),
  KEY `idx_reports_status` (`status`,`id`),
  KEY `idx_reports_reporter` (`reporter_id`),
  KEY `fk_reports_handler` (`handled_by`),
  CONSTRAINT `fk_reports_handler` FOREIGN KEY (`handled_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_reports_reporter` FOREIGN KEY (`reporter_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `chk_reports_reason` CHECK (`reason` in ('spam','harassment','misinformation','hate','violence','other'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

/* ==================================================
   TABLE: role_permissions
   ================================================== */
CREATE TABLE `role_permissions` (
  `role_id` bigint(20) unsigned NOT NULL,
  `permission_id` bigint(20) unsigned NOT NULL,
  PRIMARY KEY (`role_id`,`permission_id`),
  KEY `fk_role_permissions_permission` (`permission_id`),
  CONSTRAINT `fk_role_permissions_permission` FOREIGN KEY (`permission_id`) REFERENCES `permissions` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_role_permissions_role` FOREIGN KEY (`role_id`) REFERENCES `roles` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

/* ==================================================
   TABLE: roles
   ================================================== */
CREATE TABLE `roles` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `slug` varchar(64) NOT NULL,
  `name` varchar(100) NOT NULL,
  `scope` enum('platform','organization') NOT NULL DEFAULT 'platform',
  `description` varchar(255) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_roles_slug_scope` (`slug`,`scope`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

/* ==================================================
   TABLE: tag_lifecycle_audit
   ================================================== */
CREATE TABLE `tag_lifecycle_audit` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `tag_id` bigint(20) unsigned NOT NULL,
  `event` varchar(60) NOT NULL,
  `actor_id` bigint(20) unsigned DEFAULT NULL,
  `reason` varchar(255) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_tag_lifecycle_tag` (`tag_id`),
  KEY `idx_tag_lifecycle_event` (`event`),
  KEY `fk_tag_lifecycle_actor` (`actor_id`),
  CONSTRAINT `fk_tag_lifecycle_actor` FOREIGN KEY (`actor_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_tag_lifecycle_tag` FOREIGN KEY (`tag_id`) REFERENCES `tags` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

/* ==================================================
   TABLE: tags
   ================================================== */
CREATE TABLE `tags` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(100) NOT NULL,
  `status` enum('active','archived') NOT NULL DEFAULT 'active',
  `archived_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_tags_name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

/* ==================================================
   TABLE: user_roles
   ================================================== */
CREATE TABLE `user_roles` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `role_id` bigint(20) unsigned NOT NULL,
  `scope_type` enum('platform','organization','department') NOT NULL DEFAULT 'platform',
  `scope_id` bigint(20) unsigned DEFAULT NULL,
  `scope_id_key` bigint(20) unsigned GENERATED ALWAYS AS (coalesce(`scope_id`,0)) STORED,
  `granted_by` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_user_role_scope_key` (`user_id`,`role_id`,`scope_type`,`scope_id_key`),
  KEY `idx_user_roles_user` (`user_id`),
  KEY `idx_user_roles_scope` (`scope_type`,`scope_id`),
  KEY `fk_user_roles_role` (`role_id`),
  KEY `fk_user_roles_granted_by` (`granted_by`),
  CONSTRAINT `fk_user_roles_granted_by` FOREIGN KEY (`granted_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_user_roles_role` FOREIGN KEY (`role_id`) REFERENCES `roles` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_user_roles_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `chk_user_roles_scope_id_positive` CHECK (`scope_id` is null or `scope_id` > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

/* ==================================================
   TABLE: users
   ================================================== */
CREATE TABLE `users` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `username` varchar(50) NOT NULL,
  `handle` varchar(50) NOT NULL,
  `email` varchar(255) NOT NULL,
  `password` varchar(255) NOT NULL,
  `display_name` varchar(100) DEFAULT NULL,
  `bio` text DEFAULT NULL,
  `avatar` varchar(255) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `status` enum('active','closed') NOT NULL DEFAULT 'active',
  `closed_at` timestamp NULL DEFAULT NULL,
  `credentials_changed_at` timestamp NULL DEFAULT NULL,
  `expertise` text DEFAULT NULL,
  `interests` text DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `username` (`username`),
  UNIQUE KEY `handle` (`handle`),
  UNIQUE KEY `email` (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

/* ==================================================
   TABLE: writ_versions
   ================================================== */
CREATE TABLE `writ_versions` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `writ_id` bigint(20) unsigned NOT NULL,
  `version` int(10) unsigned NOT NULL,
  `content` mediumtext NOT NULL,
  `edited_by` bigint(20) unsigned NOT NULL,
  `edit_reason` varchar(120) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_writ_version` (`writ_id`,`version`),
  KEY `idx_writ_versions_writ` (`writ_id`),
  KEY `fk_writ_versions_author` (`edited_by`),
  CONSTRAINT `fk_writ_versions_author` FOREIGN KEY (`edited_by`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_writ_versions_writ` FOREIGN KEY (`writ_id`) REFERENCES `writs` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

/* ==================================================
   TABLE: writs
   ================================================== */
CREATE TABLE `writs` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `public_id` char(7) NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `content` text NOT NULL,
  `created_at` timestamp NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `status` enum('draft','published','archived') NOT NULL DEFAULT 'published',
  `visibility` enum('public','unlisted','private') NOT NULL DEFAULT 'public',
  `published_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `idx_writs_public_id` (`public_id`),
  KEY `fk_writs_user` (`user_id`),
  CONSTRAINT `fk_writs_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

