UPDATE `wD_Misc` SET `value` = '186' WHERE `name` = 'Version';

-- Opt-in bot-only spectator games; see doc/bot-only-games.txt.
--
-- The automatic draw that ends a game once only bots are left is skipped for games flagged here, so a
-- moderator can start seven bots against each other and watch. Everything else about the game is
-- unchanged, and the default leaves existing games with the draw rule they have now.
--
-- Both the live table and the backup taken when a game is processed get the flag, or a restart from a
-- backup would lose it and the game would finish itself at the next phase change.
--
-- No index: the column is only ever read along with the rest of the game row. MariaDB adds a
-- default-valued column in place, without blocking reads or writes.
ALTER TABLE `wD_Games` ADD COLUMN `allowAllBots` enum('No','Yes') NOT NULL DEFAULT 'No',
    ALGORITHM=INPLACE, LOCK=NONE;
ALTER TABLE `wD_Backup_Games` ADD COLUMN `allowAllBots` enum('No','Yes') NOT NULL DEFAULT 'No',
    ALGORITHM=INPLACE, LOCK=NONE;
