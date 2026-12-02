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

require_once(l_r('lib/variant.php'));
require_once(l_r('objects/members.php'));
require_once(l_r('objects/scoringsystem.php'));
require_once(l_r('objects/groupUserToUserLinks.php'));

/**
 * Prints data on a game, and loads and manages the collections of members which this game contains.
 * Most used to display the summary, when not loaded as processGame
 *
 * @package Base
 * @subpackage Game
 */
class Game
{
	public static function mapType() 
	{
		if ( isset($_REQUEST['largemap'] ) )
			return 'large';
		elseif ( isset($_REQUEST['mapType']) )
			switch($_REQUEST['mapType'])
			{
				case 'large':
				case 'xml':
				case 'small':
				case 'json':
					return $_REQUEST['mapType'];
			}

		return (isset($_REQUEST['DATC'])?'large':'small');
	}

	public static function mapFilename($gameID, $turn, $mapType=false)
	{
		if( $mapType==false ) $mapType = self::mapType();

		if( defined('DATC') )
			$folder='datc/maps';
		else
			$folder=self::gameFolder($gameID);

		$filename=$turn.'-'.$mapType.'.map';

		return $folder.'/'.$filename;
	}

	/**
	 * The Redis key holding a game's "turn|phase". A board tells the SSE server the turn and phase it shows when
	 * it connects, and the SSE server compares them with this to tell whether the board missed the game being
	 * processed while it wasn't connected (sse-server/server.js sendMissedEvents). It is set whenever a game's
	 * turn or phase changes, and game/playercontext sets it when it is missing.
	 */
	public static function turnPhaseCacheKey($gameID)
	{
		return 'gameTurnPhase_'.intval($gameID);
	}

	/**
	 * @param bool $onlyIfMissing Leave a value which is already cached alone. For callers which have only read the
	 *	game and so may hold an older turn and phase than a process which has just changed and cached them.
	 */
	public static function cacheTurnPhase($gameID, $turn, $phase, $onlyIfMissing=false)
	{
		global $Redis;

		try
		{
			if( !isset($Redis) ) return;

			$value = intval($turn).'|'.$phase;
			// Expires so that finished games' keys don't build up; game/playercontext sets it again if needed
			if( $onlyIfMissing )
				$Redis->setIfMissing(self::turnPhaseCacheKey($gameID), $value, 30*24*60*60);
			else
				$Redis->set(self::turnPhaseCacheKey($gameID), $value, 30*24*60*60);
		}
		catch(Exception $e) { }
	}

	/**
	 * For when the cached turn and phase may be wrong, e.g. a change to them was rolled back. Boards connecting to
	 * the SSE server are told to check the game themselves until it is set again.
	 */
	public static function wipeTurnPhaseCache($gameID)
	{
		global $Redis;

		try
		{
			if( isset($Redis) )
				$Redis->delete(self::turnPhaseCacheKey($gameID));
		}
		catch(Exception $e) { }
	}

	public static function wipeCache($gameID, $turn=false)
	{
		global $Redis;

		// The game/status API's cache of the game's archived turns (see GameState::loadArchiveRows())
		try
		{
			if( isset($Redis) )
				$Redis->delete('gameStateArchive_'.intval($gameID));
		}
		catch(Exception $e) { }

		$dir = self::gameFolder($gameID);

		// The game's public JSON files are in the same folder, but aren't wiped; libGameFiles rewrites them as
		// the game changes, so there are always files for clients to load.
		if( defined('DATC') )
			libCache::wipeDir($dir, '*json*');
		else
			libCache::wipeDir($dir, ( $turn===false ? '*.*' : '*'.$turn.'-*.*'), array('libGameFiles', 'isGameFile'));
	}

	/**
	 * Create a tree-like folder for a game in a given base folder. e.g. gameFolder('../mapstore',12345)
	 * will return '../mapstore/123/12345', and make sure that that directory exists.
	 * This is used for storing maps, and orderlogs.
	 *
	 * @param $baseDirectory The base directory to write to
	 * @param $gameID The gameID
	 * @return string The game folder
	 */
	public static function gameFolder($gameID)
	{
		if( defined('DATC') )
			return 'datc/maps';
		else
			return libCache::dirID('games',$gameID);
	}

	public static $validPhases = array('Pre-game', 'Diplomacy', 'Retreats', 'Builds', 'Finished');
	/**
	 * The game ID
	 * @var int
	 */
	public $id;

	public $variantID;
	public $Variant;

	/**
	 * The MD5 hash of the game's password
	 * @var string
	 */
	public $password;

	/**
	 * The in-game turn, 0 = Spring 1919, 1 = Autumn 1919
	 * @var int
	 */
	public $turn;

	/**
	 * The game phase: 'Pre-game', 'Diplomacy', 'Retreats', 'Builds', 'Finished'
	 * @var int
	 */
	public $phase;

	public $attempts;

	/**
	 * The deadline when the game must next be processed, a UNIX timestamp
	 * @var int
	 */
	public $processTime;

	/**
	 * True if the game is private
	 * @var bool
	 */
	public $private;

	/**
	 * The game's name
	 * @var string
	 */
	public $name;

	/**
	 * The conditions under which the game ended; 'Won', 'No', 'Drawn'
	 * @var int
	 */
	public $gameOver;

	/**
	 * The number of points in the pot
	 * @var int
	 */
	public $pot;

	/**
	 * The number of minutes per phase, defaults to 1440(24 hours)
	 *
	 * @var int
	 */
	public $phaseMinutes;

	/**
	 * The number of minutes per phase to switch to later. Defaults to $phaseMinutes.
	 *
	 * @var int
	 */
	public $nextPhaseMinutes;

	/**
	 * The number of minutes after the game starts when $phaseMinutes is switched to $nextPhaseMinutes. Defaults to -1 (never).
	 * @var int
	 */
	public $phaseSwitchPeriod;

	// Arrays of aggregate objects
	/**
	 * An array of Member(/processMember) objects indexed by countryID
	 */
	public $Members;

	/**
	 * An object of type ScoringSystem that provides the information needed to calculate game scores
	 * @var ScoringSystem
	 */
	public $Scoring;

	/**
	 * Winner-takes-all/Points-per-supply-center
	 * @var string
	 */
	public $potType;

	/**
	 * draw-votes-public/draw-votes-hidden
	 * @var string
	 */
	public $drawType;

	/**
	 * Not-processing/Processing/Crashed/Paused
	 * @var string
	 */
	public $processStatus;

	/**
	 * Only used if the game is paused; the amount of seconds remaining until the next turn once the pause is over
	 *
	 * @var int
	 */
	public $pauseTimeRemaining;

	/**
	 * The minimum bet required to join the game; refreshed after each new turn, null if not joinable.
	 *
	 * @var int
	 */
	public $minimumBet;

	/**
	 * Anonymous or not, Yes or No
	 *
	 * @var string
	 */
	public $anon;

	/**
	 * Regular, PublicPressOnly, NoPress
	 *
	 * @var string
	 */
	public $pressType;

	public $lockMode='';

	/**
	 * Normal/Strict
	 * If Strict all players must have completed their orders before the game will proceed.
	 */
	public $missingPlayerPolicy;

	/**
	 * The minimum value for Reliability Rating before a player can join this game
	 */
	public $minimumReliabilityRating;

	/**
	 * The minimum value for identity score before a player can join this game
	 */
	public $minimumIdentityScore;

	/**
	 * The relationship policy, which sets what the criteria are for users with suspected/declared/verified relationships
	 * 'ModStrong'
	 * 'ModMid'
	 * 'ModWeak'
	 * 'MemberSuspicionStrong'
	 * 'MemberSuspicionMid'
	 * 'MemberSuspicionWeak'
	 * 'DeclaredStrong'
	 * 'DeclaredMid'
	 * 'DeclaredWeak'
	 * 'DeclaredOnly'
	 * 'GroupOnly'
	 */
	public $relationshipRestrictions;

	public $phaseMinutesRB;

	public $civilDisorderInfo;

	/**
	 * The number of allowed NMRs per player before they are set in Civil Disorder.
	 */
	public $excusedMissedTurns;

	/**
	 * Is the game made of up members only, 1 member and bot(s), or mixed.
	 */
	public $playerTypes;

	/** Opt-in spectator games continue when only bots remain. */
	public $allowAllBots = 'No';


	/**
	 * The time the game was started, a UNIX timestamp. Initialized as -1.
	 * @var int
	 */
	public $startTime, $finishTime;

	/**
	 * User id of the game director or null if no director
	 * @var int|null
	 */
	public $directorUserID;

	/**
	 * User id of the tournament director or null if no director
	 * @var int|null
	 */
	public $tournamentDirectorUserID;

	/**
	 * User id of the co-tournament director or null if no director
	 * @var int|null
	 */
	public $tournamentCodirectorUserID;

	/**
	 * User id of the user who created this game, if it is a sandbox game
	 * @var int|null
	 */
	public $sandboxCreatedByUserID;

	public $grCalculated, $gameMasterUserID, $relationshipLimit, $suspicionLimit, $identityRequirement, $minimumNMRScore;

	/**
	 * @param int/array $gameData The game ID of the game to load, or the array of its database row
	 * @param string[optional] $lockMode The database locking phase to use; no locking by default
	 */
	public function __construct($gameData, $lockMode = NOLOCK)
	{
		global $DB;
		
		$this->lockMode = $lockMode;

		/* If a Game has already been loaded it gets moved out of the way
		 *
		 * We have to use $GLOBALS['Game'] instead of global $Game;, because global $Game; only
		 * creates a reference to the global, and unsetting it doesn't unset the global itself.
		 * Unsetting $GLOBALS['Game'] unsets the global itself, not just the local reference.
		 */
		unset($GLOBALS['Game']);

		$GLOBALS['Game'] = $this;

		if ( is_array($gameData) ) // && $lockMode == NOLOCK Sometimes a game record is fetched and locked before being constructed here
			$this->loadRow($gameData);
		else
		{
			if( is_array($gameData) )
				$this->id = (int)$gameData['id'];
			else
				$this->id = (int) $gameData;

			$this->load();
		}

		$this->loadMembers();
		$this->loadCDs();
		switch ($this->potType) {
		case 'Points-per-supply-center':
				$this->Scoring = new ScoringPPSC($this);
				break;
		case 'Winner-takes-all':
				$this->Scoring = new ScoringWTA($this);
				break;             
		case 'Unranked':
				$this->Scoring = new ScoringUnranked($this);
				break;             
		case 'Sum-of-squares':
				$this->Scoring = new ScoringSoS($this);
				break;             
		default:
			trigger_error("Unknown pot type '".$this->potType."'");
				break;

		}
		// TODO: Make this check work with variants properly
		//if( !( defined("DATC") or $this->phase != "Diplomacy" or count($this->Members->ByID) == count($this->Variant->countries) ) )
		//	trigger_error("Game loaded incorrectly");

		if( $this->processStatus=='Paused' )
		{
			if( (isset($this->processTime)||!is_null($this->processTime))
				|| (!isset($this->pauseTimeRemaining) || is_null($this->pauseTimeRemaining) ))
			{
				// This is a hack to fix a bug where the pause time remaining was not set correctly, which often happens with sandbox games
				$DB->sql_put("UPDATE wD_Games SET processTime = NULL, pauseTimeRemaining = 600 WHERE id = ".$this->id);
				$DB->sql_put("COMMIT"); // Save the change
				// Continue to log as an error instead of moving on so that this is tracked and properly fixed
				trigger_error(l_t("Paused game timeout values incorrectly set, please refresh the page."));
			}
		}
		elseif( $this->processStatus!='Crashed' && (
			( isset($this->pauseTimeRemaining)||!is_null($this->pauseTimeRemaining) )
			|| ( !isset($this->processTime)||is_null($this->processTime) ) ) )
			trigger_error(l_t("Not-paused game process-time values incorrectly set."));
	}

	private $isMemberInfoHidden;

	/**
	 * Is the given user ID a director of this game, either game director, tournament director or tournament codirector
	 * @return boolean
	 */
	public function isDirector($userID)
	{
		return ($this->directorUserID != null && $this->directorUserID == $userID) 
			|| ($this->tournamentDirectorUserID != null && $this->tournamentDirectorUserID == $userID) 
			|| ($this->tournamentCodirectorUserID != null && $this->tournamentCodirectorUserID == $userID);
	}
	/**
	 * Should members be hidden for this game and this viewer?
	 *
	 * @return boolean
	 */
	public function isMemberInfoHidden()
	{
		global $User;

		if ( !isset($this->isMemberInfoHidden) )
		{
			/*
			 * Members aren't hidden if either:
			 * - The game isn't anonymous
			 * - The game is finished
			 * - The user is a moderator who isn't in the game
			 */
			if ( $this->anon == 'No' || $this->phase == 'Finished' || $this->hasModeratorPowers())
			{                                                        
				$this->isMemberInfoHidden = false;
			}
			else
			{
				$this->isMemberInfoHidden = true;
			}
		}

		return $this->isMemberInfoHidden;
	}

	public function getAlternatives(){
		$alternatives = array();
		$alternatives[] = $this->Variant->link();

		$pressTypeMap = [
			'NoPress' => 'No messaging',
			'RulebookPress' => 'Rulebook press',
			'PublicPressOnly' => 'Public messaging only',
		];
		
		if ( $pressType = $pressTypeMap[$this->pressType] ?? false ){
			$alternatives[] = l_t( $pressType );
		}

		if( $this->allowAllBots == 'Yes' ) $alternatives[] = l_t('Bot-only spectator game');

		$playerTypeMap = [
			'Mixed' => 'Fill with Bots',
			'MemberVsBots' => 'Bot Game',
		];

		if( $playerType = $playerTypeMap[$this->playerTypes] ?? false ){
			$alternatives[] = l_t( $playerType );
		}

		if( $this->anon == 'Yes' ){
			$alternatives[] = l_t( 'Anonymous players' );
		}

		$alternatives[] = $this->Scoring->longName();

		if( $this->drawType == 'draw-votes-hidden' ){
			$alternatives[] = l_t( 'Hidden draw votes' );
		}

		if( $this->missingPlayerPolicy == 'Wait' ){
			$alternatives[] = l_t( 'Wait for orders' );
		}

		if( !is_null($this->sandboxCreatedByUserID) ){
			$alternatives[] = l_t( 'Sandbox game' );
		}

		return $alternatives;
	}

	/**
	 * This is a special case of isMemberInfoHidden that returns true if a moderator is seeing the member info (and a normal user wouldn't)
	 *
	 * @return boolean
	 */                                                                                                                                    
	public function moderatorSeesMemberInfo() 
	{                                                                                            
		global $User;

		return (!($this->anon == 'No' || $this->phase == 'Finished') && $this->hasModeratorPowers());
	}

	public function hasModeratorPowers() 
	{
		global $User;

		return ($User->type['Moderator'] && !isset($this->Members->ByUserID[$User->id]));
	}

	function loadRow(array $row)
	{
		foreach( $row as $name=>$value )
		{
			$this->{$name} = $value;
		}

		// If there is a password the game is private
		$this->private = isset($this->password);

		$this->Variant = $GLOBALS['Variants'][$this->variantID];
	}   
	
	function isClassicGame()
	{
		return $this->Variant->name == 'Classic' || $this->Variant->name == 'ClassicGvI' || $this->Variant->name == 'ClassicFvA';
	}
	function usePointAndClickUI()
	{
		global $User;

		return $this->isClassicGame()
			&& (defined('PLAYNOW') || !isset($User) || !$User->type['User'] || $User->isMapUIPointAndClick() || (isset($_REQUEST['view']) && $_REQUEST['view'] == 'pointAndClick') )
			&& !(isset($_REQUEST['view']) && ( $_REQUEST['view'] == 'dropDown' || $_REQUEST['view'] == 'canvas' ));
			//&& is_null($this->sandboxCreatedByUserID); // Sandbox games currently not supported for build mode in point and click UI
	}

	/**
	 * Whether board.php should show the canvas point-and-click map (javascript/wd/canvasboard.js) instead of the map
	 * image and the drop-down order form: the user's "Legacy point and click" map UI option, or view=canvas. The
	 * canvas board draws any variant from its variant.json, so unlike the /game/ board this isn't limited to Classic.
	 * view=dropDown and view=pointAndClick override the option, as they do for usePointAndClickUI().
	 */
	function useCanvasBoard()
	{
		global $User;

		// It reads the game through the API, which a logged-out visitor can't call
		if( !isset($User) || !$User->type['User'] ) return false;

		if( !empty($_REQUEST['view']) )
			return $_REQUEST['view'] == 'canvas';

		return $User->isMapUILegacyPointAndClick();
	}

	function watched() 
	{
        global $User;

		return $User->isWatchingGame($this->id);
	}
	function watch() 
	{
        global $DB, $User;

		if (! $this->watched())
		{
		        $DB->sql_put('INSERT INTO wD_WatchedGames (gameID, userID) VALUES ('.$this->id. ','.$User->id.')');
		        $DB->sql_put('COMMIT');
		}
	}

	function unwatch() 
	{
        global $DB, $User;

	    if ($this->watched())
		{
			$DB->sql_put('DELETE from wD_WatchedGames WHERE gameID='. $this->id . ' AND userID='. $User->id);// . $this->id . ' AND userID=' . $User->id);
			$DB->sql_put('COMMIT');
		} 
	}

	function loadCDs() 
	{
		global $DB;

        $this->civilDisorderInfo = array();

		$tabl = $DB->sql_tabl('SELECT userID, countryID, turn, SCCount from wD_CivilDisorders where gameID='. $this->id);
		while ( $row = $DB->tabl_hash($tabl) )
		{
			$this->civilDisorderInfo[$row['userID']] = $row;
		}
	}

	// Get a game row with all the expected columns etc, using the locking mode given
	public static function fetchRow($gameID, $lockMode = NOLOCK)
	{
		global $DB;

		return $DB->sql_hash("SELECT
			g.id,
			g.variantID,
			LOWER(HEX(g.password)) as password,
			g.turn,
			g.phase,
			g.processTime,
			g.name,
			g.gameOver,
			g.attempts,
			g.pot,
			g.potType,
			g.phaseMinutes,
			g.phaseMinutesRB,
			g.nextPhaseMinutes,
			g.phaseSwitchPeriod,
			g.processStatus,
			g.pauseTimeRemaining,
			g.minimumBet,
			g.anon,
			g.pressType,
			g.missingPlayerPolicy,
			g.drawType,
			g.minimumReliabilityRating,
			g.excusedMissedTurns,
			g.playerTypes,
			g.allowAllBots,
			g.startTime,
			g.directorUserID,
			g.sandboxCreatedByUserID,
			t.directorID tournamentDirectorUserID,
			t.coDirectorID tournamentCodirectorUserID
			FROM wD_Games g
			LEFT JOIN wD_TournamentGames tg ON g.id = tg.gameID
			LEFT JOIN wD_Tournaments t ON t.id = tg.tournamentID
			WHERE g.id=".$gameID.' '.$lockMode);
	}
	/**
	 * Reload the variables which are stored within this object specificially, ie everything
	 * except aggregates
	 */
	function load()
	{
		$row = self::fetchRow($this->id, $this->lockMode);
		
		if ( $row === false || (! isset($row['id'])) || (! $row['id']) )
		{
			libHTML::error(l_t("Game not found; ensure a valid game ID has been given. Check that this game hasn't been canceled, you may have received a message about it on your <a href='index.php' class='light'>home page</a>."));
		}

		$this->loadRow($row);
	}

	/**
	 * Reload the Members array
	 */
	function loadMembers()
	{
		$this->Members = $this->Variant->Members($this);
	}

	function isJoinable()
	{
		global $User;

		if( $this->Members->isJoined() ) return false;

        if ( array_key_exists($User->id,$this->civilDisorderInfo) ) return false;

		if( !$User->type['User'] ) return false;
		if( $this->allowAllBots == 'Yes' ) return false;

		switch($this->phase)
		{
			case 'Finished': return false;
			case 'Pre-game':
				if(count($this->Members->ByID)==count($this->Variant->countries))
					return false;
				elseif(is_null($this->minimumBet) || $User->points < $this->minimumBet )
					return false;
				else
					return true;
			default:
				if(count($this->Members->ByStatus['Left'])==0)
					return false;
				elseif(is_null($this->minimumBet) || $User->points < $this->minimumBet )
					return false;
				else
					return true;
		}
	}

	/**
	 * A textual representation of the game over conditions
	 *
	 * @param bool[optional] $map Optional, false by default. If true the text will be without HTML, for the map
	 *
	 * @return string Either HTML or text depending on whether map.php is calling
	 */
	function gameovertxt($map=FALSE)
	{
		assert ('$this->gameOver != "No"');

		switch($this->gameOver)
		{
			case 'Won':
				foreach($this->Members->ByStatus['Won'] as $Winner);
				return l_t('Game won by %s',($map ? $Winner->username : $Winner->profile_link() ));

			case 'Drawn':
				return l_t('Game drawn');
		}
	}

	/**
	 * Return the in-game turn in text format. 0 = Spring 1901 , 1 = Autumn 1901, etc.
	 * It can use the Game object's turn, or a supplied $gdate
	 *
	 * @param int[optional] $turn If this optional parameter is not supplied the Game's turn is used
	 *
	 * @return string The game turn in text format
	 */
	function datetxt($turn = false)
	{
		if( $turn === false )
			$turn = $this->turn;

		return $this->Variant->turnAsDate($turn);
	}

	/**
	 * The Game's phase in textual format
	 *
	 * @return string
	 */
	function modetxt()
	{
		return $this->phase;
	}

	/**
	 * Check whether this game will be considered a "live" game.
	 * @return true if phase minutes are less than 60.
	 **/
	function isLiveGame()
	{
		return $this->phaseMinutes < 60;
	}

	protected function getMissedTurnMinutes()
	{
		if ($this->phaseMinutesRB != -1) {
			return $this->phaseMinutesRB;
		}
		else
		{
			return $this->phaseMinutes;
		}
	}

	/**
	 * Return the total number of minutes for the current phase
	 * 
	 * @return int
	 */
	protected function getCurPhaseMinutes()
	{
		if ($this->phaseMinutesRB != -1 && ($this->phase == "Retreats" || $this->phase == "Builds")) {
			return $this->phaseMinutesRB;
		}
		else
		{
			return $this->phaseMinutes;
		}
	}

	/**
	 * Return the minimum number of minutes for a phase.
	 * This should be used for calculating grace period.
	 * 
	 * @return int
	 */
	protected function getMinPhaseMinutes()
	{
		if ($this->phaseMinutesRB != -1) {
			return $this->phaseMinutesRB;
		}
		else
		{
			return $this->phaseMinutes;
		}
	}

	/**
	 * Return the next process time in textual format, in terms of time remaining
	 *
	 * @return string
	 */
	function processTimetxt()
	{
		if ( $this->processTime < time() )
			return l_t("Now");
		else
			return libTime::remainingText($this->processTime);
	}

	static function gamesCanProcess()
	{
		global $Misc;

		static $gamesCanProcess;

		if( !isset($gamesCanProcess) )
		{
			$gamesCanProcess=true;

			if( defined('DATC') )
				$gamesCanProcess = true;
			elseif( $Misc->Panic )
				$gamesCanProcess = false;
			elseif( (time()-$Misc->LastProcessTime) > Config::$downtimeTriggerMinutes*60 )
				$gamesCanProcess = false;
		}

		return $gamesCanProcess;
	}

	/**
	 * Do we need to be processed? Once locked this gives the final test that the game
	 * is ready to go through. Checks if either everyone is ready or the time is up,
	 * and always gives false if the game is finished.
	 *
	 * @return boolean
	 */
	function needsProcess()
	{
		global $Misc;

		/*
		 * - Games are processing as normal
		 * - The game isn't finished
		 * - The game isn't crashed or paused
		 * - The game isn't in wait mode and missing a players completed moves
		 * - The game is either:
		 * 		- Out of time for the phase
		 * 		- Or either:
		 * 			- It's a normal order-related phase and everyone is ready to proceed
		 * 			- Or it's a pre-game phase and enough people have joined, and it's not a live game
		 */
		if( self::gamesCanProcess() && $this->phase!='Finished' && $this->processStatus=='Not-processing' &&
			( $this->Members->isCompleted() || $this->missingPlayerPolicy!='Wait' ) && (
				time() >= $this->processTime
				|| ( ($this->phase!='Pre-game' && $this->Members->isReady() )
					|| ($this->phase=='Pre-game' && count($this->Members->ByID)==count($this->Variant->countries) && !($this->isLiveGame()) ) )
				)
			)
			return true;
		else
			return false;
	}
    /**
     * Game name
     * @return string
     */
    function titleBarName()
    {
        return $this->name;
    }
}

