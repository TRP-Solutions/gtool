CREATE TABLE `msgid` (
    `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
    `msgid` varchar(50) NOT NULL,
    `da_DK` text CHARACTER SET utf8mb3 COLLATE utf8mb3_general_ci NOT NULL DEFAULT '',
    `en_GB` text CHARACTER SET utf8mb3 COLLATE utf8mb3_general_ci NOT NULL DEFAULT '',
    `sv_SE` text CHARACTER SET utf8mb3 COLLATE utf8mb3_general_ci NOT NULL DEFAULT '',
    `nb_NO` text CHARACTER SET utf8mb3 COLLATE utf8mb3_general_ci NOT NULL DEFAULT '',
    `fi_FI` text CHARACTER SET utf8mb3 COLLATE utf8mb3_general_ci NOT NULL DEFAULT '',
    `de_DE` text CHARACTER SET utf8mb3 COLLATE utf8mb3_general_ci NOT NULL DEFAULT '',
    `nl_NL` text CHARACTER SET utf8mb3 COLLATE utf8mb3_general_ci NOT NULL DEFAULT '',
    `tr_TR` text CHARACTER SET utf8mb3 COLLATE utf8mb3_general_ci NOT NULL DEFAULT '',
    `el_GR` text CHARACTER SET utf8mb3 COLLATE utf8mb3_general_ci NOT NULL DEFAULT '',
    `es_ES` text CHARACTER SET utf8mb3 COLLATE utf8mb3_general_ci NOT NULL DEFAULT '',
    `is_IS` text CHARACTER SET utf8mb3 COLLATE utf8mb3_general_ci NOT NULL DEFAULT '',
    `et_EE` text CHARACTER SET utf8mb3 COLLATE utf8mb3_general_ci NOT NULL DEFAULT '',
    `usage` text NOT NULL DEFAULT '',
    `context` text NOT NULL DEFAULT '',
    `locked` tinyint(1) NOT NULL DEFAULT 0,

    PRIMARY KEY (`id`),
    UNIQUE KEY `msgid` (`msgid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;


CREATE TABLE `msgstr` (
	`msgid_id` int(10) unsigned NOT NULL,
	`locale` varchar(5) NOT NULL,
	`str` text NOT NULL,
	PRIMARY KEY (`msgid_id`,`locale`),
	FOREIGN KEY (`msgid_id`) REFERENCES `msgid` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Add context and locked columns to msgid table
ALTER TABLE `msgid`
ADD COLUMN `context` TEXT NOT NULL DEFAULT '' AFTER `usage`,
ADD COLUMN `locked` TINYINT(1) NOT NULL DEFAULT 0 AFTER `context`;