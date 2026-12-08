-- Written by vendor/bin/phpspec symfony:schema: do not edit.
-- migrations: 43343c18a0e31919d50f1d11fdb0576fe0690c8c
SET FOREIGN_KEY_CHECKS=0;
CREATE TABLE `booking` (
  `id` int NOT NULL AUTO_INCREMENT,
  `event_id` int NOT NULL,
  `seats` int NOT NULL,
  `reference` varchar(64) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `UNIQ_BOOKING_REFERENCE` (`reference`),
  KEY `IDX_BOOKING_EVENT` (`event_id`),
  CONSTRAINT `FK_BOOKING_EVENT` FOREIGN KEY (`event_id`) REFERENCES `event` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
CREATE TABLE `doctrine_migration_versions` (
  `version` varchar(191) NOT NULL,
  `executed_at` datetime DEFAULT NULL,
  `execution_time` int DEFAULT NULL,
  PRIMARY KEY (`version`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
CREATE TABLE `event` (
  `id` int NOT NULL AUTO_INCREMENT,
  `name` varchar(50) NOT NULL,
  `seats_left` int NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
INSERT INTO `doctrine_migration_versions` VALUES ('DoctrineMigrations\\Version20261208000000', '2026-12-08 16:18:03', '8');
SET FOREIGN_KEY_CHECKS=1;
