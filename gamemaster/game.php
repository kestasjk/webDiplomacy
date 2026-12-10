<?php
/*
    Copyright (C) 2004-2010 Kestas J. Kuliukas

	This file is part of webDiplomacy.

    webDiplomacy is free software: you can redistribute it and/or modify
    it under the terms of the GNU Affero General Public License as published by
    the Free Software Foundation, either version 3 of the License, or
    (at your option) any later version.

    webDiplomacy is distributed in the hope that it will be useful,
    but WITHOUT ANY WARRANTY; without even the implied warranty of
    MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
    GNU General Public License for more details.

    You should have received a copy of the GNU Affero General Public License
    along with webDiplomacy.  If not, see <http://www.gnu.org/licenses/>.
 */

defined('IN_CODE') or die('This script can not be run by itself.');

require_once(l_r('gamemaster/gamemaster.php'));

require_once(l_r('objects/game.php'));
require_once(l_r('gamemaster/members.php'));
require_once(l_r('ghostratings/calculations.php'));
require_once(l_r('lib/botonlygames.php'));

/**
 * This class creates games, joins players up to games, manages the passing of games
 * from phase to phase, decides when they're over and allocates points when they are,
 * etc. It is the most general part of the gamemaster, just about all game manipulation
 * occurs within this class.
 *
 * @package GameMaster
 */
class processGame extends Game
{
	/**
	 * Apply the vote given: Draw/Cancel/Pause/Concede
	 */
	function applyVote($vote)
	{
		assert('$this->phase != "Finished"');
		if($this->phase != "Pre-game")
		{
			//$this->gamelog(l_t('Applying vote'));

			switch($vote)
			{
				case 'Draw': $this->setDrawn(); break;
				case 'Cancel': $this->setCancelled(); break;
				case 'Pause': $this->togglePause(); break;
				case 'Concede': $this->setConcede(); break;
			}
		}
	}

	/**
	 * The game can't start; not enough players. Send messages, refund points, erase game.
	 */
	function setNotEnoughPlayers()
	{
		$this->Members->setNotEnoughPlayers();

		processGame::eraseGame($this->id);

		// This will be caught by gamemaster.php
		throw new Exception("Abandoned", 12345);
	}

	/**
	 * The game has been abandoned. Send messages, erase game.
	 */
	function setAbandoned()
	{
		assert('$this->phase != "Finished"');

		$this->Members->setAbandoned();

		processGame::eraseGame($this->id);

		// This will be caught by gamemaster.php
		throw new Exception("Abandoned", 12345);
	}

	/**
	 * The game has been cancelled. Send messages, refund points, erase game.
	 */
	function setCancelled()
	{
		assert('$this->phase != "Finished"');

		$this->Members->setCancelled();

		processGame::eraseGame($this->id);
	}

	/**
	 * An array of game related tables used by backup functions. The table name is the key,
	 * and the game-id column is the field.
	 * $gameTables[$tableName]=$idColumn
	 *
	 * @var array
	 */
	protected static $gameTables=array(
			'Games'=>'id',
			'Members'=>'gameID',
			'Orders'=>'gameID',
			'TerrStatus'=>'gameID',
			'Units'=>'gameID',
			'GameMessages'=>'gameID',
			'TerrStatusArchive'=>'gameID',
			'MovesArchive'=>'gameID'
		);

	/**
	 * An array of game related table columns used by backup functions to avoid column changes breaking backup functions. The table name is the key.
	 * $gameTables[$tableName]=array('id','name','etc')
	 *
	 * @var array
	 */
	protected static $gameTableColumns=array(
			'Games'=>'variantID;id;turn;phase;processTime;pot;name;gameOver;processStatus;password;potType;pauseTimeRemaining;minimumBet;phaseMinutes;phaseMinutesRB;nextPhaseMinutes;phaseSwitchPeriod;anon;pressType;attempts;missingPlayerPolicy;directorUserID;minimumReliabilityRating;minimumNMRScore;drawType;excusedMissedTurns;finishTime;playerTypes;allowAllBots;startTime;grCalculated',
			'Members'=>'id;userID;gameID;countryID;status;timeLoggedIn;bet;missedPhases;newMessagesFrom;supplyCenterNo;unitNo;votes;pointsWon;gameMessagesSent;orderStatus;hideNotifications;excusedMissedTurns;groupTag',
			'Orders'=>'id;gameID;countryID;type;unitID;toTerrID;fromTerrID;viaConvoy',
			'TerrStatus'=>'id;terrID;occupiedFromTerrID;standoff;gameID;occupyingUnitID;retreatingUnitID;countryID',
			'Units'=>'id;type;terrID;countryID;gameID',
			'GameMessages'=>'id;timeSent;message;turn;toCountryID;fromCountryID;gameID;phaseMarker',
			'TerrStatusArchive'=>'terrID;turn;standoff;gameID;countryID',
			'MovesArchive'=>'gameID;turn;terrID;countryID;unitType;success;dislodged;type;toTerrID;fromTerrID;viaConvoy'
		);
	/**
	 * Returns an array of game IDs in the backup tables.
	 *
	 * @return array
	 */
	static function backedUpGames()
	{
		global $DB;

		//self::backupTables();

		$tabl = $DB->sql_tabl(
			"SELECT b.id, b.name, g.id FROM wD_Backup_Games b
			LEFT JOIN wD_Games g ON ( b.id = g.id )"
		);

		$games = array();
		while( list($id, $name, $liveID) = $DB->tabl_row($tabl) )
			$games[]=array($id,($id==$liveID ? '<a href="board.php?gameID='.$id.'">'.$name.'</a>' : $name));

		return $games;
	}

	/**
	 * Deletes all the backup tables.
	 */
	static function wipeBackups()
	{
		global $DB;

		foreach(self::$gameTables as $tableName=>$idColName)
			$DB->sql_put("DROP TABLE IF EXISTS wD_Backup_".$tableName);
	}

	/**
	 * Restores a game from a backup table, or throws an exception if it isn't in a backup table.
	 * Will erase the live game before restoring it from backup.
	 *
	 * @param $gameID The game ID
	 */
	static function restoreGame($gameID)
	{
		global $DB;

		list($countLive) = $DB->sql_row("SELECT COUNT(id) FROM wD_Games WHERE id = ".$gameID);
		list($countBackup) = $DB->sql_row("SELECT COUNT(id) FROM wD_Backup_Games WHERE id = ".$gameID);

		if ( $countBackup == 0 )
			throw new Exception(l_t("Game does not exist in backups, cannot restore."));

		if ( $countLive > 0 )
			self::eraseGame($gameID);

		foreach(self::$gameTables as $tableName=>$idColName)
		{
			$cols = implode(',',explode(';',self::$gameTableColumns[$tableName]));
			$DB->sql_put(
				"INSERT INTO wD_".$tableName." (".$cols.") 
				SELECT ".$cols." FROM wD_Backup_".$tableName." WHERE ".$idColName." = ".$gameID
			);
		}

		$DB->sql_put("COMMIT");
	}

	/**
	 * Create the backup tables
	 */
	static private function backupTables()
	{
		global $DB;

		foreach(self::$gameTables as $tableName=>$idColName)
			$DB->sql_put("CREATE TABLE IF NOT EXISTS wD_Backup_".$tableName." LIKE wD_".$tableName);
	}

	/**
	 * Backup a certain game, will create the tables needed if not present, and delete the game from
	 * the backup tables if already backed up.
	 *
	 * @param $gameID
	 */
	static function backupGame($gameID, $commitNow=true)
	{
		global $DB;

		//self::backupTables();

		foreach(self::$gameTables as $tableName=>$idColName)
			$DB->sql_put("DELETE FROM wD_Backup_".$tableName." WHERE ".$idColName." = ".$gameID);

		foreach(self::$gameTables as $tableName=>$idColName)
		{
			$cols = implode(',',explode(';',self::$gameTableColumns[$tableName]));
			$DB->sql_put(
				"INSERT INTO wD_Backup_".$tableName." (".$cols.")
				SELECT ".$cols." FROM wD_".$tableName." WHERE ".$idColName." = ".$gameID
			);
		}
		$DB->sql_put("INSERT INTO wD_Backup_Log (gameID, `timestamp`, isExported) VALUES (".$gameID.", ".time().", 0) ON DUPLICATE KEY UPDATE `timestamp` = ".time().", isExported = 0");

		if ( $commitNow )
			$DB->sql_put("COMMIT");
	}

	/**
	 * Return an array of backup data for this gameID for each table *warning: includes game messages*
	 */
	static function getBackupData($gameID)
	{
		global $DB;
		$backupDataset = array();
		foreach(self::$gameTables as $tableName=>$idColName)
		{
			$cols = implode(',',explode(';',self::$gameTableColumns[$tableName]));
			$tabl = $DB->sql_tabl(
				"SELECT ".$cols." FROM wD_Backup_".$tableName." WHERE ".$idColName." = ".$gameID
			);
			$backupDataset[$tableName] = array();
			while($row = $DB->tabl_hash($tabl))
				$backupDataset[$tableName][] = $row;
		}
		return $backupDataset;
	}

	/**
	 * Given a backup dataset generated above generate SQL that will import the dataset into the database (do not use on untrusted input)
	 */
	static function restoreBackupData($gameID, $backupDataset)
	{
		global $DB;
		
		$buf = '';

		foreach(self::$gameTables as $tableName=>$idColName)
		{
			foreach($backupDataset[$tableName] as $row)
			{
				$escaped_values = array();
				foreach($row as $value) $escaped_values[] = "'".str_replace("'","\'",$value)."'";
				
				$buf .= "INSERT INTO wD_".$tableName." (".implode(',', array_keys($row)).") VALUES (".implode(',',array_values($escaped_values)).");\n";
			}
		}
		return $buf;
	}

	function canMoveTurnBack()
	{
		global $User;

		if( $this->turn <= 0 || ($this->turn == 0 && $this->phase == 'Diplomacy' && $this->phase == 'Pre-game')) 
			return false;
		
		if( !isset($User) ) return false;

		if( $User->type['Admin'] ) return true;

		// The creator of a sandbox game can move it back; the IDs are compared as ints as they can be
		// strings or ints depending on where they were loaded from
		if( !is_null($this->sandboxCreatedByUserID) && intval($User->id) === intval($this->sandboxCreatedByUserID) )
			return true;
		
		return false;
	}
	/**
	 * Moves the game back a turn / returns to the Diplomacy phase. Used by admins to reprocess a game and for sandbox games.
	 */
	function moveTurnBack()
	{
		global $DB;

		if( !$this->canMoveTurnBack() ) throw new ClientForbiddenException(l_t("You do not have permission to move this game back a turn, or it is on the first turn."));

		// - Check that the game is still active and can be turned back
		if ( $this->turn < 1 )
		{
			throw new RequestException(l_t('This game cannot be turned back; it is new or is finished.'));
		}

		// - Delete current turn values
		$DB->sql_put("DELETE FROM wD_Units WHERE gameID = ".$this->id);
		$DB->sql_put("DELETE FROM wD_TerrStatus WHERE gameID = ".$this->id);
		$DB->sql_put("DELETE FROM wD_Orders WHERE gameID = ".$this->id);

		// - Calculate the turn being moved back to
		$lastTurn = ( ( $this->phase == 'Diplomacy' ) ? $this->turn-1 : $this->turn );

		// Begin moving the archives back
		{
			// - Move the old MovesArchive back to Units
			$DB->sql_put("INSERT INTO wD_Units ( type, terrID, countryID, gameID )
						SELECT unitType, terrID, countryID, gameID FROM wD_MovesArchive
						WHERE gameID = ".$this->id." AND turn = ".$lastTurn."
							/* Make sure only the Diplomacy phase unit positions are used */
							AND type IN ( 'Hold', 'Move', 'Support hold', 'Support move', 'Convoy' )");

			// - Move the old MovesArchive (JOIN Units) back to Orders
			$DB->sql_put("INSERT INTO wD_Orders (gameID, countryID, type, toTerrID, fromTerrID, viaConvoy, unitID)
						SELECT m.gameID, m.countryID, m.type, m.toTerrID, m.fromTerrID, m.viaConvoy, u.id
						FROM wD_MovesArchive m INNER JOIN wD_Units u ON ( u.terrID = m.terrID AND u.gameID = m.gameID )
						WHERE m.gameID = ".$this->id." AND m.turn = ".$lastTurn."
							/* Make sure only the Diplomacy phase unit positions are used */
							AND m.type IN ( 'Hold', 'Move', 'Support hold', 'Support move', 'Convoy' )");

			// - Move the old TerrStatusArchive back to TerrStatus
			$DB->sql_put("INSERT INTO wD_TerrStatus ( terrID, standoff, gameID, countryID, occupyingUnitID )
						SELECT t.terrID, t.standoff, t.gameID, t.countryID, u.id
						FROM wD_TerrStatusArchive t
							LEFT JOIN wD_Units u
							ON ( ".$this->Variant->deCoastCompare('t.terrID','u.terrID')." AND u.gameID = t.gameID )
						WHERE t.gameID = ".$this->id." AND t.turn = ".$lastTurn);
		}

		// - Update the game turn, phase and next process time
		$DB->sql_put("UPDATE wD_Games
					SET turn = ".$lastTurn.", phase = 'Diplomacy', gameOver='No', processTime = phaseMinutes*60+".time().",
						processStatus='Not-processing', pauseTimeRemaining=NULL
					WHERE id = ".$this->id);

		$undefeatedCountries = array();
		$tabl=$DB->sql_tabl("SELECT countryID FROM wD_Units WHERE gameID = ".$this->id." GROUP BY countryID");
		while(list($countryID) = $DB->tabl_row($tabl)) $undefeatedCountries[] = $countryID;

		// With no units left on the turn being restored (every power wiped out, or a turn whose
		// unit archive was never written) implode() gives "countryID IN ()", which is a syntax
		// error; in that case nobody is still playing.
		$DB->sql_put("UPDATE wD_Members SET votes='', orderStatus='',
			status=".( count($undefeatedCountries) ? "IF(countryID IN (".implode(',',$undefeatedCountries)."),'Playing','Defeated')" : "'Defeated'" )."
			WHERE gameID = ".$this->id);

		// The member supply-center/unit counts belong to the turn we've just discarded; recount them
		// against the restored board, so that they are displayed correctly and so that the builds
		// check at the end of the restored turn uses the right numbers.
		$this->Members->countUnitsSCs();

		// - Delete Archive values if we have moved back a turn
		// This is in the same transaction as the turn change above, as the game/status API caches the archives
		// against the game's turn/phase/processTime (see GameState::loadArchiveRows()), and would cache the
		// old archives against the new turn if it read in between.
		$DB->sql_put("DELETE FROM wD_TerrStatusArchive WHERE gameID = ".$this->id." AND turn = ".$lastTurn);
		$DB->sql_put("DELETE FROM wD_MovesArchive WHERE gameID = ".$this->id." AND turn = ".$lastTurn);

		$DB->sql_put("COMMIT");

		Game::cacheTurnPhase($this->id, $lastTurn, 'Diplomacy'); // For the SSE server

		// - Remove the invalid maps in the mapstore
		$this->load();
		Game::wipeCache($this->id);

		require_once(l_r('lib/gamemessage.php'));
		libGameMessage::send(0, 'GameMaster', l_t('This game has been moved back to %s',$this->datetxt($lastTurn)), $this->id);

		libGameFiles::refresh($this->id);
	}

	/**
	 * Deletes a live game's data. If run within Game::process() an appropriate exception should be
	 * thrown after running this.
	 *
	 * @param $gameID
	 */
	static function eraseGame($gameID, $takeBackup = true)
	{
		global $DB;

		if( $takeBackup ) self::backupGame($gameID, false);

		foreach(self::$gameTables as $tableName=>$idColName)
			$DB->sql_put("DELETE FROM wD_".$tableName." WHERE ".$idColName." = ".$gameID);

		$DB->sql_put("COMMIT");

		self::wipeCache($gameID);
		libGameFiles::delete($gameID);
	}

	/**
	 * Load a new processMembers() into $this->Members (overrides Game::loadMembers, which loads Members())
	 *
	 * Processing updates the members' rows, so lock them here, straight after the game row (Game::load()
	 * locks that) and before anything else in the transaction touches them. Otherwise a request updating
	 * one member row (e.g. timeLoggedIn in game/playercontext) can queue between a shared lock taken by
	 * a processing query (the builds wD_Orders/wD_Members join) and the later UPDATE of the same row,
	 * which deadlocks. With the rows locked up front such requests just wait for processing to finish.
	 * This is a separate query because Members::load() joins wD_Users, and FOR UPDATE on that join would
	 * lock every player's user row too. Always game row first, then members, so the order is consistent.
	 */
	function loadMembers()
	{
		global $DB;

		if( $this->lockMode == UPDATE )
			$DB->sql_tabl("SELECT id FROM wD_Members WHERE gameID = ".$this->id." FOR UPDATE");

		$this->Members = $this->Variant->processMembers($this);
	}

	/**
	 * Create a new game, insert it into the database, return the Game object.
	 *
	 * @param string $name The name of the game
	 * @param string $password The password required to join the game
	 * @param int $bet The amount which needs to be bet into the game to join initially
	 * @param string $potType 'Winner-takes-all' or 'Points-per-supply-center'
	 *
	 * @return Game The object corresponding to the new game
	 */
	public static function create($variantID, $name, $password, $bet, $potType, $phaseMinutes, $phaseMinutesRB, $nextPhaseMinutes, $phaseSwitchPeriod, $joinPeriod, $anon, $press, $missingPlayerPolicy, $drawType, $rrLimit, $excusedMissedTurns, $playerTypes, $allowAllBots = false)
	{
		global $DB;

		if ( $name == 'DATC-Adjudicator-Test' and ! defined('DATC') )
		{
			throw new Exception(l_t("The game name 'DATC-Adjudicator-Test' is reserved for the automated DATC tester."));
		}

		// Find a unique game name
		$name = substr($name,0,50);
		$unique = false;
		$i = 1;

		while ( ! $unique )
		{
			list($count) = $DB->sql_row("SELECT COUNT(id) FROM wD_Games WHERE name='".$name.($i > 1 ? '-'.$i : '')."'");

			if ( $count == 0 )
			{
				$unique = true;

			}
			elseif ( $i == 1 )
			{
				// Popular names ("test", "Bot", ...) have tens of thousands of numbered copies, so rather than trying
				// name-2, name-3, ... one query at a time, jump past the highest numbered copy. This is only a starting
				// point; the check above still confirms the name is free.
				list($maxSuffix) = $DB->sql_row("SELECT MAX(CAST(SUBSTRING(name, CHAR_LENGTH('".$name."')+2) AS UNSIGNED))
					FROM wD_Games
					WHERE name LIKE '".addcslashes($name,'%_')."-%'
						AND SUBSTRING(name, CHAR_LENGTH('".$name."')+2) REGEXP '^[0-9]{1,9}\$'");
				$i = max(2, (int)$maxSuffix + 1);
				$name = substr($name,0,50-strlen('-'.$i));
			}
			else
			{
				$i++;
				$name = substr($name,0,50-strlen('-'.$i));
			}
		}

		/*
		 * The password is not salted, because it's given out to several people anyway and it
		 * isn't worth changing the existing behaviour.
		 */
		$pTime = time() + $joinPeriod*60;
		$pTime = $pTime - fmod($pTime, 300) + 300;	// for short game & phase timer
		$startTime = 0;
		$DB->sql_put("INSERT INTO wD_Games
					SET variantID=".$variantID.",
						name = '".$name.($i > 1 ? '-'.$i : '')."',
						potType = '".$potType."',
						pot = 0, /* This will receive the first player's bet soon */
						minimumBet = ".$bet.",
						anon = '".$anon."',
						pressType = '".$press."',
						".( $password ? "password = UNHEX('".md5($password)."')," : "").
						"processTime = ".$pTime.",
						phaseMinutes = ".$phaseMinutes.",
						phaseMinutesRB = ".$phaseMinutesRB.",
						nextPhaseMinutes = ".$nextPhaseMinutes.",
						phaseSwitchPeriod = ".$phaseSwitchPeriod.",
						missingPlayerPolicy = '".$missingPlayerPolicy."',
						drawType='".$drawType."', 
						minimumReliabilityRating=".$rrLimit.",
						excusedMissedTurns = ".$excusedMissedTurns.",
						playerTypes = '".$playerTypes."',
						allowAllBots = '".($allowAllBots ? 'Yes' : 'No')."',
						startTime = ".$startTime);

		$gameID = $DB->last_inserted();

		$Variant=libVariant::loadFromVariantID($variantID);
		return $Variant->processGame($gameID);
	}

	/**
	 * Set the game as crashed, if it has been found to have been set to Processing for a long period. Also
	 * sends messages to the players notifying them.
	 */
	function crashed()
	{
		global $Misc, $DB;

		assert('$this->processStatus != "Paused"');

		//$this->gamelog('Game crashed');

		// The game has crashed
		$this->Members->sendToPlaying('No',l_t('The game has not completed a process cycle, due to either a '.
		'software problem (e.g. a bug) or a hardware failure (e.g. overloading). It has been stopped until '.
		'an admin checks on it.'));

		$DB->sql_put(
			"UPDATE wD_Games
			SET processStatus = 'Crashed', processTime = NULL, attempts=0
			WHERE id = ".$this->id
		);

		$this->processStatus = 'Crashed';
		unset($this->processTime);

		$Misc->GamesCrashed++;

		$Misc->write();
	}

	/**
	 * Create a new game from a game ID; create the parent for UPDATE so that
	 * no-one else can process this game at the same time
	 *
	 * @param int $id Game ID
	 */
	public function __construct($id)
	{
		if( is_array($id) ) $id=(int)$id['id'];

		$GLOBALS['GAMEID'] = (int)$id;

		parent::__construct((int)$id, UPDATE);
	}

	/**
	 * Find the minimum number of points needed to join the game, or NULL if it can't be joined. Will be the cheapest
	 * CD player or the price of joining pre-game, or null. Should be run whenever the status of a member changes.
	 */
	public function resetMinimumBet()
	{
		global $DB;

		$minimumBet=false;
		if ( $this->phase == 'Pre-game' )
		{
			if ( count($this->Members->ByID)<count($this->Variant->countries) )
				{
				// The old logic here did not work in many cases, pre game everyone should be entering the game with the same bet,
				// there is no need to do anything fancy to figure it out.
				// $minimumBet = ceil($this->pot / count($this->Members->ByID));
				list($getMinBet) = $DB->sql_row("select min(bet) from wD_Members where gameID = ".$this->id);
				$minimumBet = $getMinBet;
			}
		}
		elseif ( $this->phase != 'Finished' && count($this->Members->ByStatus['Playing']) > 0)
		{
			$minimumBet = $this->Members->pointsLowestCD();
		}

	// The new value isn't the same, and it isn't comparing false with null (which are the same in this case)
	// This really needs to be cleaned up so that it isn't relying on how true/false/null work.
		if ( ($minimumBet === 0 || $minimumBet !== $this->minimumBet) && !( $minimumBet===false && is_null($this->minimumBet)) )
		{
			$DB->sql_put("UPDATE wD_Games SET minimumBet = ".($minimumBet !== false?$minimumBet:'NULL')." WHERE id=".$this->id);
			$this->minimumBet = $minimumBet;
		}
	}

	/**
	 * Record NMRs by entering any NMRs into wD_MissedTurns.
	 * 
	 * See gamemaste/gamemaster.php updateReliabilityRating for the code that uses wD_MissedTurns to calculate reliability ratings
	 * 
	 * @return array A list of member ids corresponding to members who missed the deadline
	 */
	private function recordNMRs()
	{
		global $DB;

		// Don't record NMRs for bot games
		if( $this->playerTypes == 'MemberVsBots' ) return;
	
		// detect which players NMR this turn, exclude anyone who is left to avoid giving them unearned un-excused missed turns. 
		$tabl = $DB->sql_tabl("SELECT m.id 
				FROM wD_Members m 
				WHERE m.gameID = ".$this->id." 
					AND m.status='Playing'
					AND EXISTS(SELECT o.id FROM wD_Orders o WHERE o.gameID = m.gameID AND o.countryID = m.countryID)
					AND NOT m.orderStatus LIKE '%Saved%' AND NOT m.orderStatus LIKE '%Ready%' AND NOT m.orderStatus LIKE '%Completed%'");
		
		$nmrs = array();
		while( list($id) = $DB->tabl_row($tabl) )
			$nmrs[] = $id;

		if( count($nmrs) > 0 )
		{
			if ($this->phaseMinutes > 60)
			{
				// Insert a Missed Turn for anyone who missed the turn, accounting for systemExcused and samePeriodExcused
				$DB->sql_put("INSERT INTO wD_MissedTurns (gameID, userID, countryID, turn, bet, SCCount, forcedByMod, systemExcused, modExcused, turnDateTime, modExcusedReason, 
						samePeriodExcused, liveGame)
						SELECT m.gameID, m.userID, m.countryID, ".$this->turn." as turn, m.bet, m.supplyCenterNo, 0, 
						/* System excused if there are excusedMissedTurns remaining for this member, else not system excused */
						CASE WHEN excusedMissedTurns > 0 THEN 1 ELSE 0 END,
						 0,".time().",'', 
						/* Same period excused if it has been less than 24 hours since the last missed turn for this member */
						CASE WHEN (
							SELECT COUNT(1) 
							FROM wD_MissedTurns 
							WHERE userID = m.userID 
								AND turnDateTime > ".time()." - (24*60*60)
								AND systemExcused = 0 
								AND modExcused = 0 
								AND samePeriodExcused = 0
						) > 0 THEN 1 ELSE 0 END, 
						0
						FROM wD_Members m
						WHERE m.id IN ( ".implode(',',$nmrs).")");
			}
			// Prevent NMR's in live games from being same period excused to prevent someone from re-taking over their position endlessly. 
			else
			{
				// Insert a Missed Turn for anyone who missed the turn, accounting for systemExcused and samePeriodExcused
				$DB->sql_put("INSERT INTO wD_MissedTurns (gameID, userID, countryID, turn, bet, SCCount, forcedByMod, systemExcused, modExcused, turnDateTime, modExcusedReason, samePeriodExcused, liveGame)
						SELECT m.gameID, m.userID, m.countryID, ".$this->turn." as turn, m.bet, m.supplyCenterNo, 0, CASE WHEN excusedMissedTurns > 0 THEN 1 ELSE 0 END, 0,".time().",'', 0, 1
						FROM wD_Members m
						WHERE m.id IN ( ".implode(',',$nmrs).")");
			}
		}
		 
		// register a missed turn for each member who NMRed
		$this->Members->registerNMRs($nmrs);
		
		return $nmrs;
	}

	/**
	 * Resets the phase timer to one phase time.
	 */
	protected function resetProcessTime() 
	{
		global $DB;
		$this->processTime = time() + $this->getCurPhaseMinutes()*60;
		$DB->sql_put("UPDATE wD_Games SET processTime = ".$this->processTime." WHERE id = ".$this->id);
	}

	/**
	 * Resets the phase timer to one phase time or 24 hours, which is shorter.
	 */
	protected function resetProcessTimeForMissedTurns() 
	{
		global $DB;
	
		$newProcessTime = time() + 1440*60;
		$minPhaseMinutes = $this->getMinPhaseMinutes();
		if ($minPhaseMinutes < 1440)
		{
			$newProcessTime = time() + $minPhaseMinutes*60;
		}

		$this->processTime = $newProcessTime;
		$DB->sql_put("UPDATE wD_Games SET processTime = ".$this->processTime." WHERE id = ".$this->id);
	}

	/**
	 * If enough time has passed, switch to the next phase time.
	 */
	private function switchPhaseTime()
	{
		global $DB;

		// Only impact live games.
		if ($this->phaseMinutes > 60) return;

		// If there's no phase switch needed then return.
		if ($this->phaseSwitchPeriod < 1) return;

		// If the live game has already been changed nothing to do.
		if ($this->phaseMinutes == $this->nextPhaseMinutes) return;

		// If the start time isn't filled out then return.
		if ($this->startTime == 0) return; 

		// If the current time minus the start time is less than the time till phase switch then it isn't time to alter the phase yet.
		if ((time() - $this->startTime) < $this->phaseSwitchPeriod * 60) return;

		$newPhaseMinutes = $this->nextPhaseMinutes;
		$this->phaseMinutes = $newPhaseMinutes;
		$this->processTime = time()+($newPhaseMinutes*60);

		$DB->sql_put("UPDATE wD_Games SET phaseMinutes = ".$this->phaseMinutes.", phaseMinutesRB = -1, processTime = ".$this->processTime." WHERE id = ".$this->id);
	}

	/**
	 * If the start time has not been set, set it to the current time.
	 */
	function initializeStartTime()
	{
		global $DB;
		
		if ($this->startTime == 0)
		{
			$this->startTime = time();

			$DB->sql_put("UPDATE wD_Games SET startTime = ".$this->startTime." WHERE id = ".$this->id);
		}
	}

	/**
	 * Process; the main gamemaster function for managing games; processes orders, adjudicates them,
	 * applies the results, creates new orders, updates supply center/army numbers, and moves the
	 * game onto the next phase (or updates it as won)
	 */
	function process()
	{
		global $DB;

		//$this->gamelog('Beginning process');

		require_once(l_r('gamemaster/orders/order.php'));
		require_once(l_r('gamemaster/orders/diplomacy.php'));
		require_once(l_r('gamemaster/orders/retreats.php'));
		require_once(l_r('gamemaster/orders/builds.php'));
		require_once(l_r('gamemaster/adjudicator/pregame.php'));
		require_once(l_r('gamemaster/adjudicator/diplomacy.php'));
		require_once(l_r('gamemaster/adjudicator/retreats.php'));
		require_once(l_r('gamemaster/adjudicator/builds.php'));

		/*
		 * Process the game. In a nutshell:
		 *
		 * Handling of NMRs:
		 * - Register a turn process for each player (for RR)
		 * - Make a note of any NMRs 
		 * - Handle NMRs
		 * 
		 * Actual Processing:
		 * - If NMRs by active members, postpone processing, else
		 * - Adjudicate
		 * 		- Save the current state of the game (Units,Orders,TerrStatus) to the archives if we have entered a new turn
		 * 		- Wipe the game's orders
		 * - Re-count the number of units and supply centers each member has
		 * - Move to the next phase or set the game to over
		 * - Wipe old TerrStatus information if entering a new turn
		 * - Create new orders for the current phase
		 * - Set the next date for game processing
		 */

		 /*
		 * If the required amount of time has passed, switch the game's phaseMinutes.
		 */
		$this->switchPhaseTime();

		/*
		* Register the turn for each member with orders and update their phase count
		*/
		$this->Members->registerTurn();		
		
		/*
		 * Register NMRs for this turn process. 
		 */
		$this->recordNMRs();

		/*
		 * Handle the NMRs. This method does record 
		 */
		$this->Members->handleNMRs();
			
 		// If all remaining players NMRed the same turn put all Left players back into the game and Draw.
		if (count($this->Members->ByStatus['Playing']) == 0)
		{
			require_once(l_r('lib/gamemessage.php'));
			$drawMessage = 'Game was drawn due to at all remaining members failing to enter orders.';
			libGameMessage::send('Global','GameMaster', $drawMessage);

			foreach($this->Members->ByStatus['Left'] as $Member)
			{
				$this->Members->ByStatus['Playing'][$Member->id] = $Member;
				unset($this->Members->ByStatus['Left'][$Member->id]);
			}

			$this->setDrawn();
		}
		elseif( $this->Members->withActiveNMRs() )
		{
			require_once(l_r('lib/gamemessage.php'));
			/*
			 * There are NMRs by active members. The game will not be processed, but instead
			 * the phase will be extended.
			 * 
			 * All orders are unreadied, the phase time is reset and members are notified.
			 */
			$extendMessage = 'Game was extended due to at least 1 member failing to enter orders and having an excused missed turn available. This has un-readied all orders.';
			
			$this->Members->unreadyMembers();
			$this->resetProcessTimeForMissedTurns();
			$this->Members->notifyGameExtended();
			
			libGameMessage::send('Global','GameMaster', $extendMessage);
		} 
		else 
		{
			/*
			 * Except for wiping redundant TerrStatus data after a new turn and generating new orders
			 * this function is the only place which will interact with and manipulate the Orders,
			 * Moves, TerrStatus, Units and *Archive tables
			 *
			 * Also, except for pre-game adjudication, this function doesn't interact with Games or Members
			 */
			$this->adjudicate();

			/*
			 * The phase has been processed; Units and TerrStatus are fully updated, archives
			 * have been taken now only Games and Members need to be updated, and new orders added
			 */
			$this->Members->countUnitsSCs();

			/*
			 * Move to a new phase, and also a new turn if necessary. The turn changes when it's a
			 * new Diplomacy phase that hasn't come from a Pre-game phase, or when it's a Finished
			 * phase
			 * This function will also check to see if the game is now finished. Once complete Game
			 * and Members will be up-to-date with the next turn
			 *
			 * This is the function that calls the set* functions, indicating member/game
			 * win/loss/draw etc, and giving points and messages accordingly.
			 */
			$newTurn = $this->changePhase();

			if ( $newTurn )
			{
				/*
				 * We have entered a new turn; clean the TerrStatus records of the previous turn's
				 * retreatingUnitID, occupiedFromTerrID, standoff data, which is no longer valid.
				 */

				$this->cleanTerrStatus();
			}

			if ( $this->phase == 'Finished' )
			{
				/*
				 * The game has finished, all that remains is to remove the TerrStatus
				 * and Units data from the active tables
				 */
				$DB->sql_put("DELETE FROM wD_TerrStatus WHERE gameID = ".$this->id);
				$DB->sql_put("DELETE FROM wD_Units WHERE gameID = ".$this->id);
			}
			else
			{
				// If the game hasn't finished let the active players know the game is in a new phase
				if( $this->phase != 'Finished' )
					$this->Members->notifyGameProgressed();

				/*
				 * The minimum-bet-to-join may have changed, based on supply-centers or people who have
				 * newly Left or been Defeated, recalculate the minimum bet here.
				 */
				$this->resetMinimumBet();

				$this->generateOrders();
				
				$this->resetProcessTime();
			}
		}
		
		//Anytime the phase changes checks for force draws if only bots are left.
		if (libBotOnlyGames::shouldCheckAutomaticDraw($this->playerTypes, $this->phase, $this->allowAllBots))
		{
			$playerCount = count($this->Members->ByStatus['Playing']);
			$botCount = 0;
			foreach($this->Members->ByStatus['Playing'] as $Member)
			{
				$userPassed = new User($Member->userID);
				if($userPassed->type['Bot']) 
				{
					$botCount += 1;
				}
			}
			if ($playerCount == $botCount) 
			{
				$this->setDrawn();
			}
		}
	}

	function generateOrders()
	{
		global $DB;

		/*
		 * We are moving on to the next phase; create new orders, and set players who
		 * have new orders to no longer be ready
		 */
		switch($this->phase)
		{
			case 'Diplomacy':
				$PO = $this->Variant->processOrderDiplomacy();
				$PO->create();
				break;
			case 'Retreats':
				$PO = $this->Variant->processOrderRetreats();
				$PO->create();
				break;
			case 'Builds':
				$PO = $this->Variant->processOrderBuilds();
				$PO->create();
				break;
		}
		
		/*
		 * Update the orderStatus of each member to None if they have no orders.
		 * 
		 * Set the orderStatusChanged to now, triggering a check for whether everyone is ready, so 
		 * that if no-one has any orders to submit this phase the game will be processed immidiately.
		 */
		$DB->sql_put("UPDATE wD_Members m
				LEFT JOIN wD_Orders o ON ( o.gameID = m.gameID AND o.countryID = m.countryID )
				SET m.orderStatus=IF(o.id IS NULL, 'None',''), orderStatusChanged=UNIX_TIMESTAMP()
				WHERE m.gameID = ".$this->id);
	}

	/**
	 * Adjudicate; taking entered orders, converting them to moves, processing the moves,
	 * applying the results of the rules.
	 */
	function adjudicate()
	{
		global $DB;

		$DB->sql_put("DELETE FROM wD_Moves WHERE gameID=".$GLOBALS['GAMEID']);

		/*
		 * Adjudicate:
		 * - Make sure all orders are complete, no half-orders
		 * - Enter the orders and units into the Moves table,
		 *   which contains all the info needed for adjudication
		 * - Process the moves table (the actual adjudication)
		 * - Apply the orders depending on whether they were successful or not
		 *   (This usually means moving/creating/destroying Units)
		 * - Wipe the Moves table
		 * - Update which countryID owns which territory (Units occupations->TerrStatus)
		 * - Archive and then wipe the orders
		 *
		 * The adjudicate functions
		 * - Do not interact with the Units or TerrStatus tables
		 * 		(with the exception of the pre-game "adjudicator")
		 * - Do not have to worry about Child coasts
		 *
		 * The processOrders module
		 * - Its interaction with the Moves table is limited to:
		 * 		- Insert moves
		 * 		- Retrieve status of moves (success or fail)
		 * - Must remember to deal with Child coasts
		 * - Update the Orders, Units, and TerrStatus tables
		 *
		 * Orders -> Moves(No coasts) -> Order success/failure
		 * -> Apply orders to Units(Coasts) and TerrStatus(No coasts)
		 * -> Update TerrStatus(No coasts) owners
		 */
		switch( $this->phase )
		{
			case 'Pre-game':
				/*
				 * If there aren't enough players this will throw an exception, which
				 * will be handled by gamemaster.php
				 */
				$adj=$this->Variant->adjudicatorPreGame();
				$adj->adjudicate();

				// At the moment we have a number indexed member list, we need countryID-indexed
				$this->loadMembers();

				return; // We don't need to do archiving/cleaning in pre-game

			case 'Diplomacy':
				$PO=$this->Variant->processOrderDiplomacy();
				$PO->completeAll();
				$PO->toMoves();

				$adj=$this->Variant->adjudicatorDiplomacy();
				$standoffs = $adj->adjudicate();

				/*
				 * Moves are archived before being applied, because Units.terrID is needed to
				 * store where units came from along with the Moves data. After applying the
				 * moves any units will have been moved, so there's no way of knowing where they
				 * came from.
				 */
				$PO->archiveMoves();
				$PO->apply($standoffs);

				unset($standoffs);

				break;

			case 'Retreats':
				$PO=$this->Variant->processOrderRetreats();
				$PO->completeAll();
				$PO->toMoves();

				$adj=$this->Variant->adjudicatorRetreats();
				$adj->adjudicate();

				$PO->archiveMoves();
				$PO->apply();

				break;

			case 'Builds':
				$PO=$this->Variant->processOrderBuilds();
				$PO->completeAll();
				$PO->toMoves();

				$adj=$this->Variant->adjudicatorBuilds();
				$adj->adjudicate();

				$PO->apply();

				/*
				 * With unit placing units aren't needed, but apply() will
				 * change some blank destroy orders, which will need to be
				 * archived
				 */
				$PO->archiveMoves();

				break;

			default:
				$PO=$this->Variant->processOrder();
		}

		// Update who owns which territories, assumes the Units table is fully updated
		$this->updateOwners();

		// Archive the results
		$this->archiveTerrStatus();

		// Wipe the orders for the next phase
		$PO->wipe();
	}

	/**
	 * Use the recently updated Units table to update the TerrStatus table,
	 * regarding who owns which territory and which units occupy which territories
	 */
	protected function updateOwners()
	{
		// (This is protected, and not private, so that the DATC code has access)
		global $DB;

		if ( 0 == ($this->turn % 2 ) )
		{
			/*
			 * It is spring, no supply centers can change owner, and if it isn't
			 * yet owned by anyone it's owned by Neutral
			 */
			$countryID = "IF(t.supply='No',u.countryID,0)";
			$updateCountryID = '';

			/*
			 * An additional query is needed so that non-supply center territories
			 * which are owned by another countryID will change:
			 */
			$DB->sql_put(
					"UPDATE wD_TerrStatus ts
					INNER JOIN wD_Territories t ON ( t.id = ts.terrID AND t.supply='No' )
					INNER JOIN wD_Units u ON ( u.gameID = ts.gameID AND ".$this->Variant->deCoastCompare('ts.terrID','u.terrID')."  )
					SET ts.countryID = u.countryID
					WHERE ts.gameID = ".$this->id."
						AND t.mapID=".$this->Variant->mapID
				);
		}
		else
		{
			$countryID = "u.countryID";
			$updateCountryID = ', countryID = VALUES(countryID)';
		}

		$DB->sql_put(
			"INSERT INTO wD_TerrStatus (gameID, terrID, countryID, occupyingUnitID )
			SELECT u.gameID,  ".$this->Variant->deCoastSelect('t.id')." as terrID, ".$countryID." as countryID, u.id as occupyingUnitID
			FROM wD_Units u
			INNER JOIN wD_Territories t ON ( ".$this->Variant->deCoastCompare('t.id','u.terrID')."  )
			LEFT JOIN wD_TerrStatus ts ON ( ts.retreatingUnitID = u.id AND ".$this->Variant->deCoastCompare('ts.terrID','u.terrID')." )
			WHERE u.gameID = ".$this->id." AND ts.id IS NULL
				AND t.mapID=".$this->Variant->mapID."
			ON DUPLICATE KEY
				UPDATE occupyingUnitID = VALUES(occupyingUnitID)".$updateCountryID);

		// - Empty all territories now without units
		$DB->sql_put(
			"UPDATE wD_TerrStatus t
			/* If this territory is occupied this join will find a match .. */
			LEFT JOIN wD_Units u ON ( ".$this->Variant->deCoastCompare('t.terrID','u.terrID')." AND u.gameID = t.gameID )
			SET occupyingUnitID = NULL
			WHERE t.gameID = ".$this->id."
				/* .. so all territories which aren't matched are updated */
				AND u.id IS NULL");

		$DB->sql_put("DELETE FROM wD_Moves WHERE gameID=".$GLOBALS['GAMEID']);
	}

	/**
	 * Archive the TerrStatus data into the TerrStatusArchive table
	 */
	public function archiveTerrStatus()
	{
		global $DB;

		$DB->sql_put("DELETE FROM wD_TerrStatusArchive
				WHERE gameID = ".$this->id." AND turn = ".$this->turn);

		$DB->sql_put("INSERT INTO wD_TerrStatusArchive
						(gameID, turn, terrID, countryID, standoff)
					SELECT gameID, ".$this->turn." as turn, terrID, countryID, standoff
					FROM wD_TerrStatus
					WHERE gameID = ".$this->id);
	}

	/**
	 * Clean the active TerrStatus records to make room for the next turn
	 */
	protected function cleanTerrStatus()
	{
		global $DB;

		$DB->sql_put(
			"UPDATE wD_TerrStatus
			SET occupiedFromTerrID = NULL,
				standoff = 'No',
				retreatingUnitID = NULL
			WHERE gameID = ".$this->id);
	}

	/**
	 * Set the next phase for this game, update the phase and increment the turn as required.
	 * (Finished isn't a new turn)
	 *
	 * @param string $phase The phase to set to next
	 * @param string[optional] $gameOver The game-over status, if the game has finished
	 *
	 * @return bool True if it's a new turn, false otherwise
	 */
	protected function setPhase($phase, $gameOver='')
	{
		global $DB;

		$turn = '';
		if ( $phase == 'Diplomacy' and $this->phase != 'Pre-game' )
		{
			// If we're moving to Diplomacy, and we're not just starting, advance a turn
			$turn = ', turn = turn + 1';
			$this->turn++;
		}

		if ( $gameOver )
		{
			$gameOver = ", gameOver = '".$gameOver."'";
			$this->gameOver = $gameOver;
		}

		$DB->sql_put("UPDATE wD_Games SET phase='".$phase."' ".$turn.$gameOver." WHERE id=".$this->id);

		$this->phase = $phase;

		// For the SSE server. This is before the change is committed, so gamemaster.php wipes it if it rolls back
		Game::cacheTurnPhase($this->id, $this->turn, $this->phase);

		return ($turn != '');
	}

	/**
	 *Gets information needed for GR from the games in a usable format.
	 *
	 *@return array memberstatus - An array that maps from player ID to status
	 *@return array SCcounts - An array that maps from player ID to SC count
	 *@return bool botGame - A boolean that is true if bots are involved
	 */
	protected function prepGR()
	{
		$SCcounts = array();
		$memberStatus = array();
		foreach($this->Members->ByOrder as $Member)
		{
			$SCcounts[$Member->userID] = $Member->supplyCenterNo;
			$memberStatus[$Member->userID] = $Member->status;
		}
		$botGame = True;
		if ($this->playerTypes == 'Members')
		{
			$botGame = False;
		}
		return array($memberStatus, $SCcounts, $botGame);
	}

	/**
	 * Set the game as Won, with the given member as the winner. Will set the game phase,
	 * distribute points, and set member data
	 *
	 * @param Member $Winner
	 */
	protected function setWon(Member $Winner)
	{
		// Game over successfully
		/*
		 * This function splits up the pot according to how the game ended, and will
		 * set the Members' status according to how they ended the game:
		 *
		 * 'Playing'/'Left' -> 'Won'/'Survived'/'Resigned'
		 * ('Defeated' status members are already set by now)
		 */
		global $DB;
		$DB->sql_put("UPDATE wD_Games SET finishTime=".time()." WHERE id=".$this->id);
		 
		$this->Members->setWon($Winner);
		
		//Do GR Stuff
		if (isset(Config::$grCategories))
		{
			if (isset(Config::$grActive))
			{
				if (Config::$grActive)
				{
				  list($memberStatus, $SCcounts, $botGame) = $this->prepGR();
				  $ghostRatings = new GhostRatings($this->id, $SCcounts, $memberStatus, $this->variantID, $this->pressType, $this->potType, $this->turn, "Won", $this->phaseMinutes, $this->Variant->supplyCenterTarget, $this->Variant->supplyCenterCount, $Winner->userID, $botGame, time());
				  $ghostRatings->processGR();
				}
			}
		}
		
		// Then the game is set to finished
		$this->setPhase('Finished', 'Won');
	}

	/**
	 * Change the game's phase, by checking to see which phase this game should change to and calling
	 * setChange to do so. Game-overs are also checked for and responded to.
	 *
	 * @return bool Returns true if changing turn, false otherwise.
	 */
	protected function changePhase()
	{
		global $DB;

		/*
		 * Pre-game -> Diplomacy (same turn)
		 * All but one / All left -> Abandoned (same turn)
		 * All but one defeated -> Won (same turn)
		 * Diplomacy and dislodged units -> Retreats (same turn)
		 * Diplomacy/Retreats and Autumn and Unit/SC imbalance -> Builds (same turn)
		 *
		 * None of the above -> Diplomacy (next turn)
		 */
		// If it's Pre-game make it Diplomacy
		if( $this->phase == 'Pre-game' )
		{
			$this->setPhase('Diplomacy');
			return false; // No TerrStatus to cache -> no need for a new year
		}

		/*
		 * In the functions below only 'Playing' and 'Left' status members are dealt with:
		 * 'Defeated' players have no bearing, and the other statuses cannot exist at this stage.
		 */

		/*
		 * The findSet* functions affect the Members arrays and Member objects and records,
		 * and will send messages, but they will not affect the rest of the game.
		 */
		// $this->Members->findSetLeft(); // This will not give points to the left, since they may come back
		$this->Members->findSetDefeated(); // This will give points to the defeated

		/*
		 * $this->Members->ByStatus can now be easily used to check abandoned/won
		 * situations by checkForWinner()
		 *
		 * checkForWinner() will detect and return the winner member object, in
		 * abandoned/victory scenarios, but will not alter the member object,
		 * this members object, or the game object in any way.
		 */
		if(false!==($Winner = $this->Members->checkForWinner()))
		{
			/*
			 * Now that we know there is a winner, either by victory or abandonment, the
			 * data-structures and records can be updated and points allocated to users
			 * who were still 'Playing' or 'Left', and are now 'Survived','Won','Defeated','Resigned'
			 */
			$this->setWon($Winner);

			return false;
		}

		/*
		 * Any members that needed to have their status changed
		 * have been changed, and the game is carrying on.
		 */
		switch($this->phase)
		{
			case 'Diplomacy':
				list($retreating) = $DB->sql_row("SELECT COUNT(retreatingUnitID)
												FROM wD_TerrStatus WHERE gameID=".$this->id);

				if($retreating)
				{
					$this->setPhase('Retreats');
					return false;
				}

			case 'Retreats':
				/*
				 * If it's autumn and we just came from Diplomacy or Retreats we may
				 * need to make some units.
				 */
				if( 0 != ($this->turn % 2) and $this->Members->checkForUnitSCDifference() )
				{
					$this->setPhase('Builds');
					return false;
				}

			default:
				$this->setPhase('Diplomacy');
				return true; // New turn!
		}
	}

	/**
	 * Toggle the game's paused status.
	 * If paused the game is unpaused, and processTime is set to now plus pauseTimeRemaining, which is then set to null.
	 * If not paused the game is paused, processTime set to null and pauseTimeRemaining set to the currently remaining time.
	 *
	 * Messages are also sent out notifying of the status change.
	 *
	 * All members which had pause votes set are unset.
	 *
	 * @param string $customMessage An alternative message to notify players with, e.g. the reason for the pause.
	 */
	public function togglePause($customMessage=false)
	{
		global $DB;

		if( $this->phase == 'Pre-game' )
			throw new Exception(l_t("This game hasn't started"));

		if( $this->phase == 'Finished' )
			throw new Exception(l_t("This game is finished"));

		if( $this->processStatus == 'Paused' )
		{
			$this->processStatus = 'Not-processing';

			$this->processTime = $this->pauseTimeRemaining + time();

			$this->pauseTimeRemaining=false;

			if( !$customMessage )
				$this->Members->notifyUnpaused();
			else
				$this->Members->sendToPlaying('No',$customMessage);
		}
		elseif( $this->processStatus == 'Not-processing' )
		{
			$this->processStatus = 'Paused';

			// Use processTime to find pauseTimeRemaining
			$this->pauseTimeRemaining = $this->processTime - time();

			$this->processTime=false;

			if( !$customMessage )
				$this->Members->notifyPaused();
			else
				$this->Members->sendToPlaying('No',$customMessage);
		}
		else
		{
			throw new Exception(l_t("This game has crashed"));
		}

		$DB->sql_put(
			"UPDATE wD_Games
			SET processStatus = '".$this->processStatus."',
				pauseTimeRemaining = ".(false===$this->pauseTimeRemaining ? "NULL" : $this->pauseTimeRemaining).",
				processTime = ".(false===$this->processTime ? "NULL" : $this->processTime)."
			WHERE id = ".$this->id);

		// Any votes to toggle the pause are now void
		$DB->sql_put("UPDATE wD_Members SET votes = REPLACE(votes,'Pause',''), votesChanged=UNIX_TIMESTAMP() WHERE gameID = ".$this->id);
	}

	/**
	 * Draw the game; archive the terrstatus and moves, delete active data, set members to drawn
	 * and distribute points among survivors equally. Also delete the current map to display the finished
	 * message on the map
	 */
	public function setDrawn()
	{
		global $DB;
		$DB->sql_put("UPDATE wD_Games SET finishTime=".time()." WHERE id=".$this->id);

		// Unpause the game so that the processTime data isn't finalized as NULL
		if( $this->processStatus == 'Paused' )
			$this->togglePause();

		$this->archiveTerrStatus();

		if ( $this->phase == 'Diplomacy' and $this->turn > 0 )
		{
			$DB->sql_put("INSERT INTO wD_MovesArchive
				( gameID, turn, terrID, countryID, unitType, success, dislodged, type, toTerrID, fromTerrID, viaConvoy )
				SELECT gameID, turn+1, terrID, countryID, unitType, success, dislodged, type, toTerrID, fromTerrID, viaConvoy
				FROM wD_MovesArchive WHERE gameID = ".$this->id." AND turn = ".($this->turn-1));
		}

		// Sets the Members statuses to Drawn as needed, gives refunds, sends messages
		$this->Members->setDrawn();
		
		//Do GR Stuff
		if (isset(Config::$grCategories))
		{
			if (isset(Config::$grActive))
			{
				if (Config::$grActive)
				{
					list($memberStatus, $SCcounts, $botGame) = $this->prepGR();
					$ghostRatings = new GhostRatings($this->id, $SCcounts, $memberStatus, $this->variantID, $this->pressType, $this->potType, $this->turn, "Drawn", $this->phaseMinutes, $this->Variant->supplyCenterTarget, $this->Variant->supplyCenterCount, 0, $botGame, time());
					$ghostRatings->processGR();
				}
			}
		}
		
		$this->setPhase('Finished', 'Drawn');

		$DB->sql_put("DELETE FROM wD_Orders WHERE gameID = ".$this->id);
		$DB->sql_put("DELETE FROM wD_Units WHERE gameID = ".$this->id);
		$DB->sql_put("DELETE FROM wD_TerrStatus WHERE gameID = ".$this->id);

		Game::wipeCache($this->id,$this->turn);
	}

	/**
	 * All players but one choosed to concede.
	 * End the game; archive the terrstatus and moves, delete active data, set members to defeated
	 * and set the Winner. Also delete the current map to display the finished
	 * message on the map
	 */
	public function setConcede()
	{
		global $DB;

		// Ensure backend that a concede cannot be applied for the wrong variant type. 
		if ( (empty(Config::$concedeVariants)) || (in_array($this->variantID, Config::$concedeVariants)) )
		{
			// Unpause the game so that the processTime data isn't finalized as NULL
			if( $this->processStatus == 'Paused' ) { $this->togglePause(); }

			$this->archiveTerrStatus();
			
			if ( $this->phase == 'Diplomacy' and $this->turn > 0 )
			{
				$DB->sql_put("INSERT INTO wD_MovesArchive
					( gameID, turn, terrID, countryID, unitType, success, dislodged, type, toTerrID, fromTerrID, viaConvoy )
					SELECT gameID, turn+1, terrID, countryID, unitType, success, dislodged, type, toTerrID, fromTerrID, viaConvoy
					FROM wD_MovesArchive WHERE gameID = ".$this->id." AND turn = ".($this->turn-1));
			}
			
			$this->Members->setConcede();
			foreach($this->Members->ByStatus['Playing'] as $Member)
				$Winner = $Member;
			if ( isset($Winner) )
				$this->setWon($Winner);

			$DB->sql_put("DELETE FROM wD_Orders WHERE gameID = ".$this->id);
			$DB->sql_put("DELETE FROM wD_Units WHERE gameID = ".$this->id);
			$DB->sql_put("DELETE FROM wD_TerrStatus WHERE gameID = ".$this->id);

			Game::wipeCache($this->id,$this->turn);
		}
	}
}

?>
