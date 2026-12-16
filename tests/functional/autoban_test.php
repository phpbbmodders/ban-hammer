<?php
/**
 *
 * Ban Hammer extension for the phpBB Forum Software package
 *
 * @copyright (c) 2026, phpBB Modders, https://www.phpbbmodders.com/
 * @license GNU General Public License, version 2 (GPL-2.0)
 *
 */

namespace phpbbmodders\banhammer\tests\functional;

/**
 * The automatic ban after a number of warnings, on both phpBB 3.3 and 4.0:
 * with the limit at 2, the first MCP warning leaves the user alone and the
 * second bans them, with a reason saying it was automatic, and with the
 * move-to-group option on, moves them into the Ban Hammer group.
 *
 * @group functional
 */
class autoban_test extends \phpbb_functional_test_case
{
	protected static function setup_extensions()
	{
		return array('phpbbmodders/banhammer');
	}

	protected function setUp(): void
	{
		parent::setUp();

		global $phpbb_root_path, $phpEx, $db, $cache, $phpbb_dispatcher;

		$db = $this->get_db();
		$cache = new \phpbb\cache\driver\dummy();
		$phpbb_dispatcher = new \phpbb_mock_event_dispatcher();

		if (!class_exists('auth_admin'))
		{
			include($phpbb_root_path . 'includes/acp/auth.' . $phpEx);
		}

		$sql = 'SELECT user_id
			FROM ' . USERS_TABLE . "
			WHERE username_clean = 'admin'";
		$result = $db->sql_query($sql);
		$admin_user_id = (int) $db->sql_fetchfield('user_id');
		$db->sql_freeresult($result);

		// See confirm_bypass_test: grant the moderator permissions directly.
		$auth_admin = new \auth_admin();
		$auth_admin->acl_set('user', 0, $admin_user_id, array('m_ban' => ACL_YES, 'm_warn' => ACL_YES), 0, true);
	}

	public function test_second_warning_bans()
	{
		$victim_id = $this->create_user('bhautobanvictim');

		$db = $this->get_db();

		// Any group the move code accepts will do; the ACP only lets admins
		// pick their own groups, but the test install has none.
		$sql = 'SELECT group_id
			FROM ' . GROUPS_TABLE . "
			WHERE group_name = 'NEWLY_REGISTERED'";
		$result = $db->sql_query($sql);
		$move_group_id = (int) $db->sql_fetchfield('group_id');
		$db->sql_freeresult($result);

		$this->set_config('bh_autoban_warnings', 2);
		$this->set_config('bh_autoban_move_group', 1);
		$this->set_config('bh_group_id', $move_group_id);
		$this->purge_cache();

		$this->login();

		// An expired warning that phpBB's cleanup task hasn't removed yet:
		// it is still in users.user_warnings, but must not count.
		$db->sql_query('INSERT INTO ' . WARNINGS_TABLE . ' ' . $db->sql_build_array('INSERT', array(
			'user_id'		=> (int) $victim_id,
			'post_id'		=> 0,
			'log_id'		=> 0,
			'warning_time'	=> time() - 400 * 86400,
		)));
		$db->sql_query('UPDATE ' . USERS_TABLE . '
			SET user_warnings = 1
			WHERE user_id = ' . (int) $victim_id);

		$this->warn($victim_id);
		$this->assertSame(array(), $this->user_ban_reasons($victim_id), 'One active warning (plus one expired) is below the limit: no ban');

		$this->warn($victim_id);
		$reasons = $this->user_ban_reasons($victim_id);
		$this->assertCount(1, $reasons, 'The second warning reaches the limit: banned');
		$this->assertStringContainsString('2', $reasons[0], 'The reason names the number of warnings');

		$sql = 'SELECT u.group_id, b.original_group_id
			FROM ' . USERS_TABLE . ' u
			LEFT JOIN phpbb_banhammer_ban_group b
				ON b.user_id = u.user_id
			WHERE u.user_id = ' . (int) $victim_id;
		$result = $db->sql_query($sql);
		$row = $db->sql_fetchrow($result);
		$db->sql_freeresult($result);

		$this->assertSame($move_group_id, (int) $row['group_id'], 'Moved into the ban group as their default group');
		$this->assertGreaterThan(0, (int) $row['original_group_id'], 'The move is tracked, with the group to restore');
	}

	/**
	 * Set a config value directly in the database.
	 *
	 * @param string	$name
	 * @param int		$value
	 * @return void
	 */
	protected function set_config($name, $value)
	{
		$db = $this->get_db();
		$db->sql_query('UPDATE ' . CONFIG_TABLE . "
			SET config_value = '" . $db->sql_escape((string) $value) . "'
			WHERE config_name = '" . $db->sql_escape($name) . "'");
	}

	/**
	 * Warn a user through the MCP, as a moderator does.
	 *
	 * @param int $user_id
	 * @return void
	 */
	protected function warn($user_id)
	{
		$crawler = self::request('GET', 'mcp.php?i=warn&mode=warn_user&u=' . (int) $user_id . '&sid=' . $this->sid, array(), false);
		$this->assert_mcp_warn_response_html();
		$form = $crawler->filter('input[name="action[add_warning]"]')->form(array(
			'warning'	=> 'autoban probe warning',
		));
		self::submit($form, array(), false);
		$this->assert_mcp_warn_response_html();
	}

	/**
	 * phpBB's usual page checks for an MCP warning page, except for one known
	 * phpBB 4.0 core warning.
	 *
	 * On phpBB master, mcp_warn.php passes an undefined $avatar_img to
	 * core.mcp_warn_user_modify_template_vars, so with debug on every warn-user
	 * page starts with "compact(): Undefined variable $avatar_img". That is a
	 * core bug, PHPBB-17752 (fix: https://github.com/phpbb/phpbb/pull/7101),
	 * not this extension's. Only that one message is removed before checking;
	 * any other debug output still fails the test. Remove this once the fix is
	 * in phpBB master.
	 *
	 * @return void
	 */
	protected function assert_mcp_warn_response_html()
	{
		$content = preg_replace(
			'#<b>\[phpBB Debug\] PHP Warning</b>: in file <b>\[ROOT\]/includes/mcp/mcp_warn\.php</b> on line <b>\d+</b>: <b>compact\(\): Undefined variable \$avatar_img</b><br />\s*#',
			'',
			self::get_content()
		);

		$this->assertStringNotContainsString('[phpBB Debug]', $content);
		$this->assertStringStartsWith('<!DOCTYPE', strtoupper(substr(trim($content), 0, 10)), $content);
		self::assert_response_status_code(200);
	}

	/**
	 * The reasons of the active username bans on a user, from whichever
	 * table the running phpBB version keeps bans in.
	 *
	 * @param int $user_id
	 * @return array
	 */
	protected function user_ban_reasons($user_id)
	{
		$db = $this->get_db();

		if (defined('BANS_TABLE'))
		{
			$sql = 'SELECT ban_reason
				FROM ' . BANS_TABLE . "
				WHERE ban_mode = 'user'
					AND ban_userid = " . (int) $user_id;
		}
		else
		{
			$sql = 'SELECT ban_reason
				FROM ' . BANLIST_TABLE . '
				WHERE ban_userid = ' . (int) $user_id;
		}
		$result = $db->sql_query($sql);
		$reasons = array();
		while ($row = $db->sql_fetchrow($result))
		{
			$reasons[] = $row['ban_reason'];
		}
		$db->sql_freeresult($result);

		return $reasons;
	}
}
