-- phpMyAdmin SQL Dump
-- version 5.2.1
-- https://www.phpmyadmin.net/
--
-- Host: 127.0.0.1
-- Generation Time: Oct 12, 2026 at 01:59 AM
-- Server version: 10.4.32-MariaDB
-- PHP Version: 8.2.12

SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
START TRANSACTION;
SET time_zone = "+00:00";


/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;

--
-- Database: `annual_investment_program_ledger`
--

-- --------------------------------------------------------

--
-- Table structure for table `aip_ref_counters`
--

CREATE TABLE `aip_ref_counters` (
  `office_code` varchar(20) NOT NULL,
  `last_number` int(10) UNSIGNED NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `audit_logs`
--

CREATE TABLE `audit_logs` (
  `audit_log_identifier` bigint(20) UNSIGNED NOT NULL,
  `user_identifier` int(10) UNSIGNED DEFAULT NULL,
  `username` varchar(80) NOT NULL,
  `role` varchar(20) NOT NULL,
  `action` varchar(80) NOT NULL,
  `reference_code` varchar(100) NOT NULL,
  `details` text NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `audit_logs`
--

-- --------------------------------------------------------

--
-- Table structure for table `dashboard_events`
--

CREATE TABLE `dashboard_events` (
  `event_identifier` bigint(20) UNSIGNED NOT NULL,
  `event_type` varchar(80) NOT NULL,
  `payload` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL CHECK (json_valid(`payload`)),
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `dashboard_peers`
--

CREATE TABLE `dashboard_peers` (
  `peer_id` varchar(120) NOT NULL,
  `events_cursor` bigint(20) UNSIGNED NOT NULL DEFAULT 0,
  `last_keepalive` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `executive_budget_entries`
--

CREATE TABLE `executive_budget_entries` (
  `budget_entry_identifier` varchar(80) NOT NULL,
  `aip_entry_identifier` varchar(80) DEFAULT NULL,
  `fiscal_year` int(10) UNSIGNED NOT NULL DEFAULT 2026,
  `implementing_office` varchar(160) NOT NULL,
  `budget_description` varchar(240) NOT NULL,
  `account_code` varchar(80) NOT NULL DEFAULT '',
  `funding_source` varchar(80) NOT NULL,
  `personal_services` decimal(15,2) NOT NULL DEFAULT 0.00,
  `maintenance_operating` decimal(15,2) NOT NULL DEFAULT 0.00,
  `financial_expenses` decimal(15,2) NOT NULL DEFAULT 0.00,
  `capital_outlay` decimal(15,2) NOT NULL DEFAULT 0.00,
  `revision` int(10) UNSIGNED NOT NULL DEFAULT 1,
  `remarks` varchar(1000) NOT NULL DEFAULT '',
  `expenditure_indexes` longtext DEFAULT NULL,
  `adopted_at` timestamp NULL DEFAULT NULL,
  `adopted_by` int(10) unsigned DEFAULT NULL,
  `created_by` int(10) UNSIGNED DEFAULT NULL,
  `updated_by` int(10) UNSIGNED DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `fiscal_years`
--

CREATE TABLE `fiscal_years` (
  `fiscal_year` int(10) UNSIGNED NOT NULL,
  `year_label` varchar(40) NOT NULL DEFAULT '',
  `status` enum('OPEN','CLOSED') NOT NULL DEFAULT 'OPEN',
  `is_active` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `fiscal_years`
--

INSERT INTO `fiscal_years` (`fiscal_year`, `year_label`, `status`, `is_active`, `created_at`) VALUES
(2026, 'FY 2026', 'OPEN', 1, '2026-10-11 03:31:51');

-- --------------------------------------------------------

--
-- Table structure for table `ledger_entries`
--

CREATE TABLE `ledger_entries` (
  `ledger_entry_identifier` varchar(80) NOT NULL,
  `owner_user_identifier` int(10) UNSIGNED DEFAULT NULL,
  `office_code` varchar(20) DEFAULT NULL,
  `fiscal_year` int(10) UNSIGNED NOT NULL DEFAULT 2026,
  `updated_by` int(10) UNSIGNED DEFAULT NULL,
  `ledger_entry_data` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL CHECK (json_valid(`ledger_entry_data`)),
  `revision` int(10) UNSIGNED NOT NULL DEFAULT 1,
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `ledger_events`
--

CREATE TABLE `ledger_events` (
  `event_identifier` bigint(20) UNSIGNED NOT NULL,
  `entry_identifier` varchar(80) DEFAULT NULL,
  `event_type` enum('created','updated','deleted','status','register','budget','audit','reset') NOT NULL,
  `revision` int(10) UNSIGNED NOT NULL DEFAULT 0,
  `actor_user_identifier` int(10) UNSIGNED DEFAULT NULL,
  `actor_name` varchar(120) NOT NULL DEFAULT '',
  `payload` mediumtext DEFAULT NULL,
  `created_at` timestamp(3) NOT NULL DEFAULT current_timestamp(3)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `ledger_events`
--


-- --------------------------------------------------------

--
-- Table structure for table `login_attempts`
--

CREATE TABLE `login_attempts` (
  `attempt_identifier` bigint(20) UNSIGNED NOT NULL,
  `username` varchar(80) NOT NULL DEFAULT '',
  `ip_address` varchar(45) NOT NULL DEFAULT '',
  `succeeded` tinyint(1) NOT NULL DEFAULT 0,
  `attempted_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `login_attempts`
--

-- --------------------------------------------------------

--
-- Table structure for table `offices`
--

CREATE TABLE `offices` (
  `office_code` varchar(20) NOT NULL,
  `office_name` varchar(160) NOT NULL,
  `sector` varchar(40) NOT NULL DEFAULT '',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `offices`
--

INSERT INTO `offices` (`office_code`, `office_name`, `sector`, `created_at`) VALUES
('CAdmin', 'Office of the City Administrator', 'General Public', '2026-10-10 15:31:19'),
('CMO', 'Office of the City Mayor', 'General Public', '2026-10-10 15:31:19'),
('CPDO', 'Office of the City Planning and Development Coordinator', 'General Public', '2026-10-10 15:31:19'),
('LCGH', 'Laoag City General Hospital', 'Social Services', '2026-10-10 15:31:19'),
('LCPMCC', 'Laoag City Public Market and Commercial Complex', 'Economic', '2026-10-10 15:31:19'),
('LCSH', 'Laoag City Slaughterhouse', 'Economic', '2026-10-10 15:31:19'),
('OAcct', 'Office of the City Accountant', 'General Public', '2026-10-10 15:31:19'),
('OCAg', 'Office of the City Agriculturist', 'Economic', '2026-10-10 15:31:19'),
('OCAss', 'Office of the City Assessor', 'General Public', '2026-10-10 15:31:19'),
('OCBO', 'Office of the City Budget Officer', 'General Public', '2026-10-10 15:31:19'),
('OCCAO', 'Office of the City Community Affairs Officer', 'General Public', '2026-10-10 15:31:19'),
('OCCR', 'Office of the City Civil Registrar', 'General Public', '2026-10-10 15:31:19'),
('OCDRRMO', 'Office of the City Disaster Risk Reduction and Management Officer', 'General Public', '2026-10-10 15:31:19'),
('OCE', 'Office of the City Engineer', 'Economic', '2026-10-10 15:31:19'),
('OCENRO', 'Office of the City Environmental and Natural Resources Officer', 'Economic', '2026-10-10 15:31:19'),
('OCGSO', 'Office of the City General Services Officer', 'General Public', '2026-10-10 15:31:19'),
('OCHO', 'Office of the City Health Officer', 'Social Services', '2026-10-10 15:31:19'),
('OCHRMO', 'Office of the City Human Resources Management Officer', 'General Public', '2026-10-10 15:31:19'),
('OCICTO', 'Office of the City Information and Communications Technology Officer', 'General Public', '2026-10-10 15:31:19'),
('OCLO', 'Office of the City Legal Officer', 'General Public', '2026-10-10 15:31:19'),
('OCMAO', 'Office of the City Communications and Media Affairs Officer', 'General Public', '2026-10-10 15:31:19'),
('OCSWDO', 'Office of the City Social Welfare and Development Officer', 'Social Services', '2026-10-10 15:31:19'),
('OCT', 'Office of the City Treasurer', 'General Public', '2026-10-10 15:31:19'),
('OCTO', 'Office of the City Tourism Officer', 'Economic', '2026-10-10 15:31:19'),
('OCVET', 'Office of the City Veterinarian', 'Economic', '2026-10-10 15:31:19'),
('OCVM.SP', 'Office of the City Vice-Mayor & Sangguniang Panlungsod', 'General Public', '2026-10-10 15:31:19'),
('OSS', 'Office of the Secretary to the Sanggunian', 'General Public', '2026-10-10 15:31:19'),
('PDAO', 'Office of the City Persons with Disability Affairs Office', 'Social Services', '2026-10-10 15:31:19'),
('PopCom', 'Office of the City Population Officer', 'Social Services', '2026-10-10 15:31:19');

-- --------------------------------------------------------

--
-- Table structure for table `review_events`
--

CREATE TABLE `review_events` (
  `review_event_identifier` bigint(20) UNSIGNED NOT NULL,
  `entry_identifier` varchar(80) NOT NULL,
  `fiscal_year` int(10) UNSIGNED NOT NULL DEFAULT 0,
  `action` enum('SUBMIT','RESUBMIT','APPROVE','REQUEST_CHANGES','REJECT','COMMENT') NOT NULL,
  `message` text DEFAULT NULL,
  `prior_status` enum('DRAFT','PENDING','POSTED','CHANGES_REQUESTED','REJECTED') DEFAULT NULL,
  `new_status` enum('DRAFT','PENDING','POSTED','CHANGES_REQUESTED','REJECTED') DEFAULT NULL,
  `revision` int(10) UNSIGNED NOT NULL DEFAULT 0,
  `actor_user_identifier` int(10) UNSIGNED DEFAULT NULL,
  `actor_name` varchar(120) NOT NULL DEFAULT '',
  `created_at` timestamp(3) NOT NULL DEFAULT current_timestamp(3)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `users`
--

CREATE TABLE `users` (
  `user_identifier` int(10) UNSIGNED NOT NULL,
  `username` varchar(80) NOT NULL,
  `display_name` varchar(120) NOT NULL,
  `role` enum('ENCODER','CPDC_ADMIN','BUDGET_ADMIN','IT_ADMIN') NOT NULL,
  `office_code` varchar(20) DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `must_change_password` tinyint(1) NOT NULL DEFAULT 0,
  `temp_password_expires_at` datetime DEFAULT NULL,
  `last_login_at` timestamp NULL DEFAULT NULL,
  `office` varchar(160) NOT NULL DEFAULT '',
  `password_hash` varchar(255) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `executive_budget_augmentations`
--

CREATE TABLE `executive_budget_augmentations` (
  `augmentation_identifier` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  `fiscal_year` int(10) UNSIGNED NOT NULL,
  `lender_budget_entry_identifier` varchar(80) NOT NULL,
  `borrower_budget_entry_identifier` varchar(80) NOT NULL,
  `expenditure_category` varchar(20) NOT NULL,
  `amount` decimal(15,2) NOT NULL,
  `remarks` varchar(1000) NOT NULL DEFAULT '',
  `status` varchar(20) NOT NULL DEFAULT 'APPROVED',
  `created_by` int(10) UNSIGNED DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `decided_by` int(10) UNSIGNED DEFAULT NULL,
  `decided_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`augmentation_identifier`),
  KEY `index_exec_budget_augmentations_lender` (`fiscal_year`,`lender_budget_entry_identifier`,`expenditure_category`),
  KEY `index_exec_budget_augmentations_borrower` (`fiscal_year`,`borrower_budget_entry_identifier`,`expenditure_category`),
  KEY `index_exec_budget_augmentations_status_year` (`fiscal_year`,`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `obligation_requests`
--

CREATE TABLE `obligation_requests` (
  `request_identifier` varchar(80) NOT NULL,
  `obr_number` varchar(80) NOT NULL,
  `fiscal_year` int(10) unsigned NOT NULL,
  `aip_entry_identifier` varchar(80) DEFAULT NULL,
  `budget_basis` enum('AIP_REGISTER','OFFICE_BUDGET') NOT NULL DEFAULT 'AIP_REGISTER',
  `office_code` varchar(20) NOT NULL,
  `request_date` date NOT NULL,
  `payee` varchar(180) NOT NULL,
  `particulars` varchar(1000) NOT NULL,
  `expense_line` enum('PS','MOOE','FE','CO') NOT NULL,
  `account_code` varchar(80) NOT NULL,
  `account_expense` varchar(240) NOT NULL,
  `amount` decimal(15,2) NOT NULL,
  `status` enum('PENDING','APPROVED','REJECTED','DISBURSED') NOT NULL DEFAULT 'PENDING',
  `revision` int(10) unsigned NOT NULL DEFAULT 1,
  `requested_by` int(10) unsigned DEFAULT NULL,
  `reviewed_by` int(10) unsigned DEFAULT NULL,
  `reviewed_at` timestamp NULL DEFAULT NULL,
  `review_remarks` varchar(1000) NOT NULL DEFAULT '',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`request_identifier`),
  UNIQUE KEY `index_obligation_requests_number` (`obr_number`),
  KEY `index_obligation_requests_year_status` (`fiscal_year`,`status`),
  KEY `index_obligation_requests_aip_line` (`aip_entry_identifier`,`expense_line`,`status`),
  KEY `index_obligation_requests_office` (`office_code`,`fiscal_year`),
  KEY `index_obligation_requests_requester` (`requested_by`),
  CONSTRAINT `foreign_key_obligation_requests_aip` FOREIGN KEY (`aip_entry_identifier`) REFERENCES `ledger_entries` (`ledger_entry_identifier`) ON DELETE RESTRICT,
  CONSTRAINT `foreign_key_obligation_requests_office` FOREIGN KEY (`office_code`) REFERENCES `offices` (`office_code`) ON DELETE RESTRICT,
  CONSTRAINT `foreign_key_obligation_requests_requester` FOREIGN KEY (`requested_by`) REFERENCES `users` (`user_identifier`) ON DELETE SET NULL,
  CONSTRAINT `foreign_key_obligation_requests_reviewer` FOREIGN KEY (`reviewed_by`) REFERENCES `users` (`user_identifier`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `users`
--

--
-- Indexes for dumped tables
--

-- Indexes for table `aip_ref_counters`
--
ALTER TABLE `aip_ref_counters`
  ADD PRIMARY KEY (`office_code`);

--
-- Indexes for table `audit_logs`
--
ALTER TABLE `audit_logs`
  ADD PRIMARY KEY (`audit_log_identifier`),
  ADD KEY `index_audit_logs_created_at` (`created_at`),
  ADD KEY `index_audit_logs_user_identifier` (`user_identifier`);

--
-- Indexes for table `dashboard_events`
--
ALTER TABLE `dashboard_events`
  ADD PRIMARY KEY (`event_identifier`),
  ADD KEY `index_dashboard_events_created_at` (`created_at`);

--
-- Indexes for table `dashboard_peers`
--
ALTER TABLE `dashboard_peers`
  ADD PRIMARY KEY (`peer_id`),
  ADD KEY `index_dashboard_peers_last_keepalive` (`last_keepalive`);

--
-- Indexes for table `executive_budget_entries`
--
ALTER TABLE `executive_budget_entries`
  ADD PRIMARY KEY (`budget_entry_identifier`),
  ADD KEY `index_executive_budget_entries_office` (`implementing_office`),
  ADD KEY `index_executive_budget_entries_aip` (`aip_entry_identifier`),
  ADD KEY `index_executive_budget_entries_fiscal_year` (`fiscal_year`),
  ADD KEY `foreign_key_executive_budget_entries_created_by` (`created_by`),
  ADD KEY `foreign_key_executive_budget_entries_updated_by` (`updated_by`),
  ADD KEY `foreign_key_executive_budget_entries_adopted_by` (`adopted_by`);

--
-- Indexes for table `fiscal_years`
--
ALTER TABLE `fiscal_years`
  ADD PRIMARY KEY (`fiscal_year`),
  ADD KEY `index_fiscal_years_active` (`is_active`);

--
-- Indexes for table `ledger_entries`
--
ALTER TABLE `ledger_entries`
  ADD PRIMARY KEY (`ledger_entry_identifier`),
  ADD KEY `index_ledger_entries_owner_user_identifier` (`owner_user_identifier`),
  ADD KEY `index_ledger_entries_updated_by` (`updated_by`),
  ADD KEY `index_ledger_entries_office_code` (`office_code`),
  ADD KEY `index_ledger_entries_fiscal_year` (`fiscal_year`);

--
-- Indexes for table `ledger_events`
--
ALTER TABLE `ledger_events`
  ADD PRIMARY KEY (`event_identifier`),
  ADD KEY `index_ledger_events_created_at` (`created_at`),
  ADD KEY `index_ledger_events_entry` (`entry_identifier`);

--
-- Indexes for table `login_attempts`
--
ALTER TABLE `login_attempts`
  ADD PRIMARY KEY (`attempt_identifier`),
  ADD KEY `index_login_attempts_lookup` (`username`,`ip_address`,`attempted_at`),
  ADD KEY `index_login_attempts_time` (`attempted_at`);

--
-- Indexes for table `offices`
--
ALTER TABLE `offices`
  ADD PRIMARY KEY (`office_code`);

--
-- Indexes for table `review_events`
--
ALTER TABLE `review_events`
  ADD PRIMARY KEY (`review_event_identifier`),
  ADD KEY `index_review_events_entry` (`entry_identifier`,`created_at`),
  ADD KEY `index_review_events_year` (`fiscal_year`),
  ADD KEY `foreign_key_review_events_actor` (`actor_user_identifier`);

--
-- Indexes for table `users`
--
ALTER TABLE `users`
  ADD PRIMARY KEY (`user_identifier`),
  ADD UNIQUE KEY `unique_users_username` (`username`),
  ADD KEY `index_users_office_code` (`office_code`);

--
-- AUTO_INCREMENT for dumped tables
--

--
-- AUTO_INCREMENT for table `audit_logs`
--
ALTER TABLE `audit_logs`
  MODIFY `audit_log_identifier` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=3070;

--
-- AUTO_INCREMENT for table `dashboard_events`
--
ALTER TABLE `dashboard_events`
  MODIFY `event_identifier` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `ledger_events`
--
ALTER TABLE `ledger_events`
  MODIFY `event_identifier` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=1760;

--
-- AUTO_INCREMENT for table `login_attempts`
--
ALTER TABLE `login_attempts`
  MODIFY `attempt_identifier` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=766;

--
-- AUTO_INCREMENT for table `review_events`
--
ALTER TABLE `review_events`
  MODIFY `review_event_identifier` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=307;

--
-- AUTO_INCREMENT for table `users`
--
ALTER TABLE `users`
  MODIFY `user_identifier` int(10) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=640;

--
-- Constraints for dumped tables
--

--
-- Constraints for table `audit_logs`
--
ALTER TABLE `audit_logs`
  ADD CONSTRAINT `foreign_key_audit_logs_user` FOREIGN KEY (`user_identifier`) REFERENCES `users` (`user_identifier`) ON DELETE SET NULL;

--
-- Constraints for table `executive_budget_entries`
--
ALTER TABLE `executive_budget_entries`
  ADD CONSTRAINT `executive_budget_entries_ibfk_1` FOREIGN KEY (`created_by`) REFERENCES `users` (`user_identifier`) ON DELETE SET NULL,
  ADD CONSTRAINT `executive_budget_entries_ibfk_2` FOREIGN KEY (`updated_by`) REFERENCES `users` (`user_identifier`) ON DELETE SET NULL,
  ADD CONSTRAINT `executive_budget_entries_ibfk_4` FOREIGN KEY (`adopted_by`) REFERENCES `users` (`user_identifier`) ON DELETE SET NULL,
  ADD CONSTRAINT `executive_budget_entries_ibfk_3` FOREIGN KEY (`aip_entry_identifier`) REFERENCES `ledger_entries` (`ledger_entry_identifier`);

--
-- Constraints for table `executive_budget_augmentations`
--
ALTER TABLE `executive_budget_augmentations`
  ADD CONSTRAINT `foreign_key_exec_budget_augmentations_lender` FOREIGN KEY (`lender_budget_entry_identifier`) REFERENCES `executive_budget_entries` (`budget_entry_identifier`) ON DELETE RESTRICT,
  ADD CONSTRAINT `foreign_key_exec_budget_augmentations_borrower` FOREIGN KEY (`borrower_budget_entry_identifier`) REFERENCES `executive_budget_entries` (`budget_entry_identifier`) ON DELETE RESTRICT,
  ADD CONSTRAINT `foreign_key_exec_budget_augmentations_creator` FOREIGN KEY (`created_by`) REFERENCES `users` (`user_identifier`) ON DELETE SET NULL,
  ADD CONSTRAINT `foreign_key_exec_budget_augmentations_decider` FOREIGN KEY (`decided_by`) REFERENCES `users` (`user_identifier`) ON DELETE SET NULL;

--
-- Constraints for table `ledger_entries`
--
ALTER TABLE `ledger_entries`
  ADD CONSTRAINT `foreign_key_ledger_entries_owner_user` FOREIGN KEY (`owner_user_identifier`) REFERENCES `users` (`user_identifier`) ON DELETE SET NULL,
  ADD CONSTRAINT `ledger_entries_ibfk_1` FOREIGN KEY (`updated_by`) REFERENCES `users` (`user_identifier`) ON DELETE SET NULL,
  ADD CONSTRAINT `ledger_entries_ibfk_2` FOREIGN KEY (`office_code`) REFERENCES `offices` (`office_code`) ON DELETE SET NULL;

--
-- Constraints for table `review_events`
--
ALTER TABLE `review_events`
  ADD CONSTRAINT `review_events_ibfk_1` FOREIGN KEY (`actor_user_identifier`) REFERENCES `users` (`user_identifier`) ON DELETE SET NULL;

--
-- Constraints for table `users`
--
ALTER TABLE `users`
  ADD CONSTRAINT `users_ibfk_1` FOREIGN KEY (`office_code`) REFERENCES `offices` (`office_code`) ON DELETE SET NULL;
COMMIT;

/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
