-- Base de données AGE (Application de Gestion des Employés)


-- Table des utilisateurs / Configuration Entreprise
CREATE TABLE IF NOT EXISTS `users` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `company_name` VARCHAR(255) NOT NULL DEFAULT '',
    `email` VARCHAR(191) NOT NULL UNIQUE,
    `password` VARCHAR(255) NOT NULL,
    `phone` VARCHAR(50) DEFAULT '',
    `address` TEXT DEFAULT '',
    `localisation` VARCHAR(255) NOT NULL DEFAULT '',
    `siret` VARCHAR(100) DEFAULT '',
    `nif` VARCHAR(100) DEFAULT '',
    `rccm` VARCHAR(100) DEFAULT '',
    `cnss_employer` VARCHAR(100) DEFAULT '',
    `currency` VARCHAR(10) DEFAULT 'FCFA',
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Limitation des tentatives de connexion par adresse IP
CREATE TABLE IF NOT EXISTS `login_attempts` (
    `ip_address` VARCHAR(45) NOT NULL PRIMARY KEY,
    `failed_attempts` TINYINT UNSIGNED NOT NULL DEFAULT 0,
    `window_started_at` DATETIME NOT NULL,
    `locked_until` DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Paramètres configurables des cotisations salariales (sans taux réglementaires présupposés)
CREATE TABLE IF NOT EXISTS `payroll_settings` (
    `user_id` INT NOT NULL PRIMARY KEY,
    `cnss_employee_rate` DECIMAL(6,3) NULL,
    `cnss_employee_ceiling` DECIMAL(12,2) NULL,
    `cnamgs_employee_rate` DECIMAL(6,3) NULL,
    `cnamgs_employee_ceiling` DECIMAL(12,2) NULL,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT `fk_payroll_settings_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table des employés
CREATE TABLE IF NOT EXISTS `employees` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `user_id` INT NOT NULL,
    `matricule` VARCHAR(50) NOT NULL,
    `nom` VARCHAR(100) NOT NULL,
    `prenom` VARCHAR(100) NOT NULL,
    `email` VARCHAR(150) NULL,
    `telephone` VARCHAR(50) NULL,
    `date_naissance` DATE NULL,
    `adresse` TEXT NULL,
    `cnss_number` VARCHAR(50) NULL,
    `cnamgs_number` VARCHAR(50) NULL,
    `poste` VARCHAR(150) NOT NULL,
    `categorie` VARCHAR(50) NOT NULL DEFAULT 'À préciser',
    `type_remuneration` ENUM('mensuel', 'journalier') NOT NULL,
    `salaire_base` DECIMAL(12,2) NOT NULL,
    `type_contrat` ENUM('CDI', 'CDD') NOT NULL,
    `date_embauche` DATE NOT NULL,
    `date_debut_contrat` DATE NOT NULL,
    `date_fin_contrat` DATE NULL,
    `statut` ENUM('actif', 'inactif') DEFAULT 'actif',
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `unique_user_matricule` (`user_id`, `matricule`),
    INDEX `idx_employees_user_id` (`user_id`),
    CONSTRAINT `fk_employee_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table des contrats avec système de corbeille / historique
CREATE TABLE IF NOT EXISTS `contracts` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `employee_id` INT NOT NULL,
    `contract_number` VARCHAR(60) NOT NULL,
    `version` INT NOT NULL DEFAULT 1,
    `type_contrat` ENUM('CDI', 'CDD') NOT NULL,
    `poste` VARCHAR(150) NOT NULL,
    `categorie` VARCHAR(50) NOT NULL DEFAULT 'À préciser',
    `type_remuneration` ENUM('mensuel', 'journalier') NOT NULL,
    `salaire_base` DECIMAL(12,2) NOT NULL,
    `date_debut` DATE NOT NULL,
    `date_fin` DATE NULL,
    `clauses_notes` TEXT NULL,
    `status` ENUM('actif', 'corbeille') NOT NULL DEFAULT 'actif',
    `corbeille_date` DATETIME NULL,
    `corbeille_reason` VARCHAR(255) NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX `idx_employee_status` (`employee_id`, `status`),
    INDEX `idx_date_fin` (`date_fin`),
    CONSTRAINT `fk_contract_employee` FOREIGN KEY (`employee_id`) REFERENCES `employees` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table des fiches de paie
CREATE TABLE IF NOT EXISTS `payslips` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `employee_id` INT NOT NULL,
    `slip_number` VARCHAR(60) NOT NULL UNIQUE,
    `period_month` INT NOT NULL,
    `period_year` INT NOT NULL,
    `period_label` VARCHAR(50) NOT NULL,
    `type_remuneration` ENUM('mensuel', 'journalier') NOT NULL,
    `taux_journalier_ou_base` DECIMAL(12,2) NOT NULL,
    `nb_jours_travailles` DECIMAL(5,1) DEFAULT 30.0,
    `salaire_brut` DECIMAL(12,2) NOT NULL,
    `primes` DECIMAL(12,2) DEFAULT 0.00,
    `indemnites` DECIMAL(12,2) DEFAULT 0.00,
    `cotisations_sociales` DECIMAL(12,2) DEFAULT 0.00,
    `retenues_fiscales` DECIMAL(12,2) DEFAULT 0.00,
    `autres_retenues` DECIMAL(12,2) DEFAULT 0.00,
    `salaire_net` DECIMAL(12,2) NOT NULL,
    `mode_paiement` VARCHAR(50) DEFAULT 'Virement bancaire',
    `commentaires` TEXT NULL,
    `generated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_period` (`period_year`, `period_month`),
    CONSTRAINT `fk_payslip_employee` FOREIGN KEY (`employee_id`) REFERENCES `employees` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Comptes séparés des responsables terrain et RH
CREATE TABLE IF NOT EXISTS `team_members` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `user_id` INT NOT NULL,
    `name` VARCHAR(150) NOT NULL,
    `email` VARCHAR(191) NOT NULL UNIQUE,
    `password` VARCHAR(255) NOT NULL,
    `role` ENUM('site_manager', 'hr') NOT NULL,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT `fk_team_member_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
    INDEX `idx_team_member_owner_role` (`user_id`, `role`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Pointages journaliers; les enregistrements associés à un bulletin ne sont plus modifiables
CREATE TABLE IF NOT EXISTS `attendance_records` (
    `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `user_id` INT NOT NULL,
    `employee_id` INT NOT NULL,
    `attendance_date` DATE NOT NULL,
    `attendance_status` ENUM('present', 'absent') NOT NULL,
    `validation_status` ENUM('pending', 'validated') NOT NULL DEFAULT 'pending',
    `used_in_payslip_id` INT NULL,
    `created_by_type` ENUM('owner', 'team') NOT NULL,
    `created_by_id` INT NOT NULL,
    `created_by_name` VARCHAR(150) NOT NULL,
    `updated_by_type` ENUM('owner', 'team') NOT NULL,
    `updated_by_id` INT NOT NULL,
    `updated_by_name` VARCHAR(150) NOT NULL,
    `validated_by_type` ENUM('owner', 'team') NULL,
    `validated_by_id` INT NULL,
    `validated_by_name` VARCHAR(150) NULL,
    `validated_at` DATETIME NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `unique_employee_attendance_date` (`employee_id`, `attendance_date`),
    INDEX `idx_attendance_tenant_date` (`user_id`, `attendance_date`, `validation_status`),
    INDEX `idx_attendance_employee_period` (`employee_id`, `attendance_date`, `used_in_payslip_id`),
    CONSTRAINT `fk_attendance_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_attendance_employee` FOREIGN KEY (`employee_id`) REFERENCES `employees` (`id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_attendance_payslip` FOREIGN KEY (`used_in_payslip_id`) REFERENCES `payslips` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Historique d'audit non modifiable depuis l'interface
CREATE TABLE IF NOT EXISTS `attendance_audit` (
    `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `attendance_record_id` BIGINT UNSIGNED NOT NULL,
    `user_id` INT NOT NULL,
    `actor_type` ENUM('owner', 'team') NOT NULL,
    `actor_id` INT NOT NULL,
    `actor_name` VARCHAR(150) NOT NULL,
    `actor_role` VARCHAR(30) NOT NULL,
    `action` ENUM('created', 'updated', 'validated', 'linked_to_payslip') NOT NULL,
    `old_values` TEXT NULL,
    `new_values` TEXT NOT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_attendance_audit_record` (`attendance_record_id`, `created_at`),
    CONSTRAINT `fk_attendance_audit_record` FOREIGN KEY (`attendance_record_id`) REFERENCES `attendance_records` (`id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_attendance_audit_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
