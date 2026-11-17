<?php
/* Copyright (C) 2026 School contributors
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

/**
 * \file    class/actions_chamilo.class.php
 * \ingroup chamilo
 * \brief   Hook: the School tools of Dolibarr's MCP server.
 */

require_once DOL_DOCUMENT_ROOT.'/core/class/commonhookactions.class.php';

/**
 * Hook class. Dolibarr loads ActionsChamilo from class/actions_chamilo.class.php for the contexts the module lists.
 */
class ActionsChamilo extends CommonHookActions
{
	/** @var DoliDB */
	public $db;

	/**
	 * @param DoliDB $db Database handler
	 */
	public function __construct(DoliDB $db)
	{
		$this->db = $db;
	}

	/**
	 * Give McpHandler one instance per tool class.
	 *
	 * @param array<string,mixed> $parameters Hook parameters
	 * @param object              $object     MCP handler
	 * @param string              $action     Action
	 * @param HookManager         $hookmanager Hook manager
	 * @return int 0
	 */
	public function addMcpTools($parameters, &$object, &$action, $hookmanager)
	{
		if (!is_array($parameters) || (($parameters['currentcontext'] ?? '') !== 'aimcp') || !isModEnabled('chamilo')) {
			return 0;
		}
		$db = $parameters['db'] ?? $this->db;
		$user = $parameters['user'] ?? null;
		$conf = $parameters['conf'] ?? null;
		if (!is_object($user) || !is_object($conf)) {
			return 0;
		}

		require_once __DIR__.'/mcp/schoolcatalogtool.class.php';
		require_once __DIR__.'/mcp/schoolstudenttool.class.php';
		require_once __DIR__.'/mcp/schoolclasstool.class.php';
		require_once __DIR__.'/mcp/schoolbillingtool.class.php';
		require_once __DIR__.'/mcp/schoolscheduletool.class.php';
		require_once __DIR__.'/mcp/schoolsynctool.class.php';

		// One array of tools, itself inside the results array: the Dolibarr 24.0.0 loader skips a bare tool object in the
		// results, so a flat list would register nothing on 24.0.0.
		$this->results = array(array(
			new SchoolCatalogTool($db, $user, $conf),
			new SchoolStudentTool($db, $user, $conf),
			new SchoolClassTool($db, $user, $conf),
			new SchoolBillingTool($db, $user, $conf),
			new SchoolScheduleTool($db, $user, $conf),
			new SchoolSyncTool($db, $user, $conf),
		));
		return 0;
	}

	/**
	 * The branch of a room, on the card of a resource (creation, edition and view): a resource of the type Room, or one
	 * that is a room of the school, shows the branch and lets the user change it. The save is done by the trigger.
	 *
	 * @param array<string,mixed> $parameters Hook parameters
	 * @param object              $object     The resource
	 * @param string              $action     Action
	 * @param HookManager         $hookmanager Hook manager
	 * @return int 0, so that the other attributes are shown too
	 */
	public function formObjectOptions($parameters, &$object, &$action, $hookmanager)
	{
		global $langs, $user;
		if (!is_array($parameters) || strpos((string) ($parameters['context'] ?? ''), 'resource_card') === false || !isModEnabled('chamilo') || !$user->hasRight('chamilo', 'read')) {
			return 0;
		}
		$langs->load('chamilo@chamilo');
		$P = MAIN_DB_PREFIX;
		$id = (int) ($object->id ?? 0);
		$room = null;
		if ($id > 0) {
			$r = $this->db->query("SELECT fk_branch FROM ".$P."chamilo_room WHERE fk_resource = ".$id);
			$room = $r ? ($this->db->fetch_object($r) ?: null) : null;
		}
		$isRoomType = ($object->fk_code_type_resource ?? '') === 'RES_ROOMS';
		$editing = in_array($action, array('create', 'edit'), true);
		if (!$room && !$isRoomType && $action !== 'create') {
			return 0;
		}

		$options = array();
		$b = $this->db->query("SELECT rowid, label FROM ".$P."chamilo_branch ORDER BY label");
		while ($b && ($o = $this->db->fetch_object($b))) {
			$options[(int) $o->rowid] = $o->label;
		}
		$current = $room ? (int) $room->fk_branch : 0;
		$label = $langs->trans('SchoolRoomBranch');
		$out = '<tr><td>'.$label.'</td><td>';
		if ($editing && $user->hasRight('chamilo', 'write')) {
			$selected = GETPOSTISSET('school_branch_id') ? GETPOSTINT('school_branch_id') : $current;
			$out .= '<select name="school_branch_id" id="school_branch_id" class="minwidth200"><option value="0">'.dol_escape_htmltag($langs->trans('SchoolNoBranch')).'</option>';
			foreach ($options as $bid => $name) {
				$out .= '<option value="'.$bid.'"'.($bid === $selected ? ' selected' : '').'>'.dol_escape_htmltag($name).'</option>';
			}
			$out .= '</select> <span class="opacitymedium">'.$langs->trans('SchoolRoomBranchHelp').'</span>';
		} elseif ($current > 0 && isset($options[$current])) {
			$out .= '<a href="'.dol_buildpath('/chamilo/room_list.php', 1).'?mainmenu=chamilo&leftmenu=schoolrooms&branch='.$current.'">'.dol_escape_htmltag($options[$current]).'</a>';
		} elseif (!$room) {
			$out .= '<span class="opacitymedium">'.$langs->trans('SchoolRoomNotARoomYet').'</span>';
		}
		$this->resprints = $out.'</td></tr>';
		return 0;
	}
}
