<?php
/**
 * RG-102 SQL guard (R2-1/2/3, R3-1/3): during an agent write only Core's own
 * draft may change, in the statement shapes $wpdb builds; nothing can make a
 * post live, and nothing it can't read safely is run.
 *
 * @package ReactWoo_Geo_Core
 */

use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/includes/agent/class-rwgc-agent-write-guard.php';

/**
 * @covers RWGC_Agent_Write_Guard
 */
class RWGC_AgentWriteGuardTest extends TestCase {

	protected function setUp(): void {
		RWGC_Agent_Write_Guard::reset();
	}

	protected function tearDown(): void {
		RWGC_Agent_Write_Guard::reset();
	}

	/** Core's own draft (7) and its revision (8); 60 and 61 belong to others. */
	private function ctx(): array {
		return array(
			'postmeta' => 'wp_postmeta',
			'allowed'  => array( 7, 8 ),
			'lookup'   => static function ( $what, array $ids ) {
				if ( 'meta_posts' === $what ) {
					return array_intersect_key( array( 501 => 7, 502 => 7, 601 => 60, 901 => 9 ), array_flip( $ids ) );
				}
				if ( 'post_rows' === $what ) {
					return array_intersect_key( array( 7 => array( 'type' => 'page', 'parent' => 0 ), 8 => array( 'type' => 'revision', 'parent' => 7 ) ), array_flip( $ids ) );
				}
				return array_intersect_key( array( 9 => 7, 62 => 60, 10 => 7, 11 => 9 ), array_flip( $ids ) ); // revision => parent (11 is a revision of revision 9).
			},
		);
	}

	private function apply( string $sql ): ?string {
		return RWGC_Agent_Write_Guard::refusal( $sql, 'apply', 'wp_posts', $this->ctx() );
	}

	private function prepare( string $sql ): ?string {
		return RWGC_Agent_Write_Guard::refusal( $sql, 'prepare', 'wp_posts', $this->ctx() );
	}

	public function test_core_draft_writes_as_wpdb_builds_them_are_allowed(): void {
		$allowed = array(
			// wp_insert_post() (new draft / revision): the id is learned from insert_id.
			"INSERT INTO `wp_posts` (`post_author`, `post_date`, `post_content`, `post_title`, `post_status`, `post_type`, `post_parent`) VALUES (3, '2026-12-25 10:00:00', 'It\\'s \\'publish\\' day', 'publish', 'draft', 'rwgc_visibility_rule', 0)",
			"INSERT INTO `wp_posts` (`post_status`, `post_type`, `post_parent`) VALUES ('inherit', 'revision', 7)",
			// wp_update_post() of the draft, guid/name updates.
			"UPDATE `wp_posts` SET `post_title` = 'Rule', `post_status` = 'draft', `post_content` = 'post_status = \\'publish\\'', `menu_order` = 0 WHERE `ID` = 7",
			"UPDATE `wp_posts` SET `guid` = 'https://x.test/?p=8' WHERE `ID` = 8",
			"UPDATE `wp_posts` SET `comment_count` = 0 WHERE `ID` = 7",
			// Revision pruning of our own draft.
			'DELETE FROM `wp_posts` WHERE `ID` = 9',
			// Post meta of our draft.
			"INSERT INTO `wp_postmeta` (`post_id`, `meta_key`, `meta_value`) VALUES (7, 'rwgc_rule_json', 'publish')",
			"UPDATE `wp_postmeta` SET `meta_value` = 'x' WHERE `post_id` = 7 AND `meta_key` = 'rwgc_rule_json'",
			"UPDATE `wp_postmeta` SET `meta_value` = 'x' WHERE `meta_id` = 501",
			'DELETE FROM wp_postmeta WHERE meta_id IN( 501,502 )',
			// Other tables are not restricted.
			"UPDATE `wp_options` SET `option_value` = 'publish' WHERE `option_name` = 'x'",
			"INSERT INTO `wp_term_relationships` (`object_id`, `term_taxonomy_id`) VALUES (7, 3)",
			'SELECT * FROM `wp_posts` WHERE `ID` = 7',
			'START TRANSACTION',
			'COMMIT',
		);
		foreach ( $allowed as $sql ) {
			$this->assertNull( $this->apply( $sql ), $sql );
		}
	}

	public function test_r5_1_revision_pruning_of_the_draft_is_allowed(): void {
		// wp_delete_post( <old revision 9 of draft 7> ) with WP_POST_REVISIONS=2.
		foreach ( array(
			"UPDATE `wp_posts` SET `post_parent` = 7 WHERE `post_parent` = 9 AND `post_type` = 'attachment'",
			"UPDATE `wp_posts` SET `post_parent` = 7 WHERE `post_parent` = 9 AND `post_type` = 'revision'",
			'DELETE FROM `wp_postmeta` WHERE `meta_id` = 901',
			'DELETE FROM `wp_posts` WHERE `ID` = 9',
		) as $sql ) {
			$this->assertNull( $this->apply( $sql ), $sql );
		}
		// R6-4: a pruned revision (11) whose parent is a revision (9) of the draft.
		foreach ( array(
			"UPDATE `wp_posts` SET `post_parent` = 9 WHERE `post_parent` = 11 AND `post_type` = 'revision'",
			'DELETE FROM `wp_posts` WHERE `ID` = 11',
		) as $sql ) {
			$this->assertNull( $this->apply( $sql ), "R6-4: {$sql}" );
		}
		foreach ( array(
			"UPDATE `wp_posts` SET `post_parent` = 60 WHERE `post_parent` = 62 AND `post_type` = 'attachment'", // Someone else's revision.
			"UPDATE `wp_posts` SET `post_parent` = 7 WHERE `post_parent` = 62 AND `post_type` = 'attachment'", // Re-parent into the draft.
			"UPDATE `wp_posts` SET `post_parent` = 7 WHERE `post_parent` = 9 AND `post_type` = 'page'",
			"UPDATE `wp_posts` SET `post_parent` = 7 WHERE `post_parent` = 60 AND `post_type` = 'attachment'", // 60 is not a revision.
			'DELETE FROM `wp_postmeta` WHERE `meta_id` = 601',
		) as $sql ) {
			$this->assertNotNull( $this->apply( $sql ), $sql );
		}
	}

	public function test_r5_3_the_draft_keeps_its_type_and_parent(): void {
		$this->assertNull( $this->apply( "UPDATE `wp_posts` SET `post_type` = 'page', `post_parent` = 0, `post_status` = 'draft' WHERE `ID` = 7" ), 'unchanged values, as wp_update_post sends them' );
		$this->assertSame( 'posts_update_type', $this->apply( "UPDATE wp_posts SET post_type = 'revision' WHERE ID = 7" ) );
		$this->assertSame( 'posts_update_parent', $this->apply( 'UPDATE wp_posts SET post_parent = 60 WHERE ID = 7' ) );
		$this->assertSame( 'posts_update_status', $this->apply( "UPDATE wp_posts SET post_status = 'inherit' WHERE ID = 7" ) );
		$this->assertNull( $this->apply( "UPDATE wp_posts SET post_status = 'inherit' WHERE ID = 8" ), 'a revision may be inherit' );
	}

	public function test_r4_1_hold_refuses_every_post_write(): void {
		foreach ( array( "UPDATE wp_posts SET post_title = 'x' WHERE ID = 7", "INSERT INTO wp_posts (post_status) VALUES ('draft')", "INSERT INTO wp_postmeta (post_id, meta_key, meta_value) VALUES (7, 'k', 'v')", 'DELETE FROM wp_posts WHERE ID = 9' ) as $sql ) {
			$this->assertNotNull( RWGC_Agent_Write_Guard::refusal( $sql, 'hold', 'wp_posts', $this->ctx() ), $sql );
		}
		$this->assertNull( RWGC_Agent_Write_Guard::refusal( "UPDATE wp_options SET option_value = 'x' WHERE option_name = 'y'", 'hold', 'wp_posts', $this->ctx() ) );
		$this->assertNull( RWGC_Agent_Write_Guard::refusal( 'SELECT 1', 'hold', 'wp_posts', $this->ctx() ) );
	}

	public function test_r7_6_hold_allows_meta_only_on_own_drafts_that_are_not_live(): void {
		$ctx             = $this->ctx();
		$ctx['own']      = array( 7 );
		$ctx['not_live'] = static function ( $id ) {
			return 7 === (int) $id;
		};
		$hold = static function ( $sql ) use ( &$ctx ) {
			return RWGC_Agent_Write_Guard::refusal( $sql, 'hold', 'wp_posts', $ctx );
		};
		$this->assertNull( $hold( "INSERT INTO wp_postmeta (post_id, meta_key, meta_value) VALUES (7, '_seo_title', 'x')" ) );
		$this->assertNull( $hold( "UPDATE wp_postmeta SET meta_value = 'y' WHERE post_id = 7 AND meta_key = '_seo_title'" ) );
		$this->assertNull( $hold( 'DELETE FROM wp_postmeta WHERE meta_id = 501' ), 'meta 501 belongs to draft 7' );
		$this->assertSame( 'hold_post_write', $hold( "INSERT INTO wp_postmeta (post_id, meta_key, meta_value) VALUES (60, 'k', 'v')" ), 'not the agent\'s draft' );
		$this->assertSame( 'hold_post_write', $hold( 'DELETE FROM wp_postmeta WHERE meta_id = 601' ) );
		$this->assertSame( 'hold_post_write', $hold( "INSERT INTO wp_postmeta (post_id, meta_key, meta_value) VALUES (7, '_rwgc_agent_provider', 'x')" ), 'provenance' );
		$this->assertSame( 'hold_post_write', $hold( "UPDATE wp_postmeta SET meta_value = 'x' WHERE post_id = 7 AND meta_key = '_RWGC_AGENT_provider'" ) );
		$this->assertSame( 'hold_post_write', $hold( "UPDATE wp_posts SET post_title = 'x' WHERE ID = 7" ), 'post rows never' );
		$this->assertSame( 'hold_post_write', $hold( "UPDATE wp_postmeta SET meta_value = 'x' WHERE meta_key = 'k'" ), 'unscoped' );
		$ctx['not_live'] = static function () {
			return false; // The draft became live.
		};
		$this->assertSame( 'hold_post_write', $hold( "INSERT INTO wp_postmeta (post_id, meta_key, meta_value) VALUES (7, '_seo_title', 'x')" ) );
	}

	public function test_r4_1_mail_and_http_are_not_blocked_while_holding(): void {
		RWGC_Agent_Write_Guard::begin( 'apply' );
		RWGC_Agent_Write_Guard::end();
		$this->assertSame( 'hold', RWGC_Agent_Write_Guard::phase() );
		$this->assertNull( RWGC_Agent_Write_Guard::block_mail( null ) );
		$this->assertFalse( RWGC_Agent_Write_Guard::block_http( false ) );
		$this->assertFalse( RWGC_Agent_Write_Guard::block_cron( null, (object) array( 'hook' => 'x' ) ), 'cron still refused' );
	}

	public function test_grok_r3_1_bypasses_are_refused(): void {
		// Grok 5x, PR #146 comment section 6, each verbatim apart from ids.
		$apply = array(
			"UPDATE wp_posts SET menu_order = menu_order--1, post_status = 'publish' WHERE ID = 269",
			"UPDATE wp_posts SET menu_order = (SELECT 0 FROM DUAL WHERE 1), post_status = 'publish' WHERE ID = 272",
			"UPDATE wp_posts, (SELECT 1 AS one FROM DUAL WHERE 1) d SET wp_posts.post_status = 'publish' WHERE wp_posts.ID = 275",
			"UPDATE wp_posts SET menu_order = 0 /*!, post_status = 'publish' */ WHERE ID = 278",
			"/*!UPDATE wp_posts SET post_status = 'publish' WHERE ID = 190 OR ID IN */ (SELECT 0)",
			"/*M!UPDATE wp_posts SET post_status = 'publish' WHERE ID = 193 OR ID IN */ (SELECT 0)",
			"/*!50000UPDATE wp_posts SET post_status = 'publish' WHERE ID = 194 OR ID IN */ (SELECT 0)",
			// The same against our own draft must also fail (live status).
			"UPDATE wp_posts SET menu_order = menu_order--1, post_status = 'publish' WHERE ID = 7",
			"UPDATE wp_posts SET menu_order = 0 /*!, post_status = 'publish' */ WHERE ID = 7",
		);
		foreach ( $apply as $sql ) {
			$this->assertNotNull( $this->apply( $sql ), "apply: {$sql}" );
		}
		foreach ( array( $apply[4], $apply[5], $apply[6], "SELECT 1 /*!, (SELECT 1) */" ) as $sql ) {
			$this->assertNotNull( $this->prepare( $sql ), "prepare: {$sql}" );
		}
	}

	public function test_r3_3_other_posts_cannot_be_changed_deleted_or_given_meta(): void {
		$refused = array(
			"UPDATE `wp_posts` SET `post_content` = 'QA3 HACKED' WHERE `ID` = 60",
			'DELETE FROM wp_posts WHERE ID=61',
			'DELETE FROM wp_posts WHERE ID = 62', // A revision of someone else's post.
			"INSERT INTO `wp_postmeta` (`post_id`, `meta_key`, `meta_value`) VALUES (60, 'x', 'y')",
			"UPDATE `wp_postmeta` SET `meta_value` = 'x' WHERE `post_id` = 60 AND `meta_key` = 'k'",
			"UPDATE `wp_postmeta` SET `meta_value` = 'x' WHERE `meta_id` = 601",
			'DELETE FROM wp_postmeta WHERE meta_id IN( 501,601 )',
			"DELETE FROM wp_postmeta WHERE meta_key = 'x'", // Every post.
			"UPDATE wp_postmeta SET meta_value = 'x' WHERE meta_id = 999", // Unknown owner.
			"UPDATE wp_posts SET post_title = 'x' WHERE ID = 7 OR ID = 60",
			"UPDATE wp_posts SET post_title = 'x' WHERE post_parent = 7",
			"UPDATE wp_posts SET post_title = 'x'", // Every post.
			"UPDATE wp_postmeta m JOIN wp_posts p ON p.ID = m.post_id SET m.meta_value = 'x' WHERE p.ID = 7",
			// OR widening from Core's own id to other or all posts.
			"UPDATE wp_posts SET post_title = 'x' WHERE ID = 7 OR ID = 60",
			"UPDATE wp_posts SET post_content = 'x' WHERE ID = 7 OR 1=1",
			"UPDATE wp_posts SET post_status = 'draft' WHERE ID = 7 OR post_status = 'publish'",
			"UPDATE wp_posts SET post_title='x' WHERE ID = 7 OR ID IN (60)",
			"UPDATE wp_postmeta SET meta_value = 'x' WHERE post_id = 7 OR post_id = 60",
			'DELETE FROM wp_postmeta WHERE post_id = 7 OR post_id > 0',
			'DELETE FROM wp_postmeta WHERE meta_id IN( 501 ) OR 1=1',
		);
		foreach ( $refused as $sql ) {
			$this->assertNotNull( $this->apply( $sql ), $sql );
		}
	}

	public function test_every_publish_path_through_sql_is_refused_during_apply(): void {
		$refused = array(
			"UPDATE `wp_posts` SET `post_status` = 'publish' WHERE `ID` = 7",
			"UPDATE wp_posts SET post_status = \"future\" WHERE ID = 7",
			"update WP_POSTS set POST_STATUS='private' where id=7",
			"UPDATE wp_posts SET post_status = 'trash' WHERE ID = 7",
			"UPDATE wp_posts p SET p.post_status = 'publish' WHERE p.ID = 7",
			"UPDATE wp_posts SET post_status = CONCAT('pub', 'lish') WHERE ID = 7",
			"UPDATE wp_posts SET post_status = @s WHERE ID = 7",
			"UPDATE wp_posts SET post_status=(SELECT 'publish') WHERE ID = 7",
			"UPDATE wp_posts /* hi */ SET post_status = 'publish' -- x\n WHERE ID = 7",
			"INSERT INTO `wp_posts` (`post_title`, `post_status`) VALUES ('x', 'publish')",
			"INSERT INTO `wp_posts` (`post_title`, `post_type`) VALUES ('x', 'page')",
			"INSERT INTO wp_posts SET post_title = 'x'",
			"INSERT INTO wp_posts (post_title, post_status) VALUES ('a', 'draft'), ('b', 'publish')",
			"INSERT INTO wp_posts (post_title, post_status) VALUES ('a', LOWER('PUBLISH'))",
			"INSERT INTO wp_posts (post_title, post_status) SELECT post_title, 'publish' FROM wp_posts",
			"INSERT INTO wp_posts (ID, post_status) VALUES (7, 'draft') ON DUPLICATE KEY UPDATE post_status = 'publish'",
			"REPLACE INTO wp_posts (ID, post_status) VALUES (7, 'draft')",
			"SET @q = 'UPDATE wp_posts SET post_status=\\'publish\\''",
			'PREPARE s FROM @q',
			'EXECUTE s',
			'CALL publish_everything()',
			'ALTER TABLE wp_posts ALTER post_status SET DEFAULT \'publish\'',
			"UPDATE wp_posts SET post_title = 'x' WHERE ID = 7; UPDATE wp_posts SET post_status = 'publish' WHERE ID = 7",
			"UPDATE wp_posts SET post_status = 'publish", // Unterminated.
		);
		foreach ( $refused as $sql ) {
			$this->assertNotNull( $this->apply( $sql ), $sql );
		}
	}

	public function test_prepare_allows_reads_only(): void {
		$this->assertNull( $this->prepare( 'SELECT ID FROM wp_posts' ) );
		$this->assertNull( $this->prepare( 'SELECT 1 -- note' ) );
		$this->assertNull( $this->prepare( 'SHOW TABLES' ) );
		foreach ( array( "INSERT INTO wp_options VALUES ('a','b')", 'UPDATE wp_postmeta SET meta_value = 1', 'DELETE FROM wp_posts', 'START TRANSACTION', "SELECT * FROM wp_users INTO OUTFILE '/tmp/x'" ) as $sql ) {
			$this->assertNotNull( $this->prepare( $sql ), $sql );
		}
	}

	public function test_comments_are_read_as_mysql_reads_them(): void {
		$this->assertSame( "update wp_posts set menu_order = menu_order--1, post_status = ?0 where id = 7", RWGC_Agent_Write_Guard::skeleton( "UPDATE wp_posts SET menu_order = menu_order--1, post_status = 'publish' WHERE ID = 7" )[0] );
		$this->assertSame( 'select 1', RWGC_Agent_Write_Guard::skeleton( "SELECT 1 -- x\n" )[0] );
		$this->assertSame( 'select 1', RWGC_Agent_Write_Guard::skeleton( 'SELECT 1 --' )[0] );
		$this->assertNull( RWGC_Agent_Write_Guard::skeleton( 'SELECT /*! 1 */' ) );
		$this->assertNull( RWGC_Agent_Write_Guard::skeleton( 'SELECT /*m! 1 */' ) );
		$this->assertSame( 'select ?0', RWGC_Agent_Write_Guard::skeleton( "SELECT '/*!x*/'" )[0], 'inside a string it is text' );
	}

	public function test_filter_learns_the_inserted_draft_and_records_refusals(): void {
		$next = 0;
		RWGC_Agent_Write_Guard::set_env(
			'wp_posts',
			'wp_postmeta',
			null,
			static function () use ( &$next ) {
				return $next;
			}
		);
		RWGC_Agent_Write_Guard::begin( 'apply' );
		RWGC_Agent_Write_Guard::allow( 7 );
		$this->assertSame( '', RWGC_Agent_Write_Guard::filter_query( "UPDATE wp_posts SET post_status = 'publish' WHERE ID = 7" ) );
		$ins  = "INSERT INTO `wp_posts` (`post_status`, `post_type`) VALUES ('inherit', 'revision')";
		$this->assertSame( $ins, RWGC_Agent_Write_Guard::filter_query( $ins ) );
		$next = 44;
		$upd  = "UPDATE `wp_posts` SET `guid` = 'g' WHERE `ID` = 44";
		$this->assertSame( $upd, RWGC_Agent_Write_Guard::filter_query( $upd ), 'the revision Core just inserted may be updated' );
		$this->assertSame( '', RWGC_Agent_Write_Guard::filter_query( "UPDATE `wp_posts` SET `guid` = 'g' WHERE `ID` = 45" ) );
		$this->assertSame( array( 'posts_update_status', 'posts_update_other' ), RWGC_Agent_Write_Guard::blocked() );
		$this->assertSame( array( 7, 44 ), RWGC_Agent_Write_Guard::allowed() );
		RWGC_Agent_Write_Guard::end();
		RWGC_Agent_Write_Guard::set_env( null );
	}

	public function test_live_transition_throws_and_notes_the_post(): void {
		RWGC_Agent_Write_Guard::begin( 'apply' );
		RWGC_Agent_Write_Guard::on_transition( 'draft', 'new', (object) array( 'ID' => 12 ) );
		$thrown = false;
		try {
			RWGC_Agent_Write_Guard::on_transition( 'future', 'draft', (object) array( 'ID' => 12 ) );
		} catch ( RWGC_Agent_Publish_Prevented $e ) {
			$thrown = true;
		}
		$this->assertTrue( $thrown );
		$this->assertSame( array( 12 ), RWGC_Agent_Write_Guard::seen() );
		$this->assertSame( array( 'transition_future' ), RWGC_Agent_Write_Guard::blocked() );
		RWGC_Agent_Write_Guard::end();
	}

	public function test_r3_5_mail_and_http_are_blocked_during_a_write(): void {
		RWGC_Agent_Write_Guard::begin( 'prepare' );
		$this->assertFalse( RWGC_Agent_Write_Guard::block_mail( null ) );
		$this->assertNotNull( RWGC_Agent_Write_Guard::block_http( false ) );
		$this->assertNotFalse( RWGC_Agent_Write_Guard::block_http( false ) );
		$this->assertSame( array( 'mail', 'http', 'http' ), RWGC_Agent_Write_Guard::blocked() );
		RWGC_Agent_Write_Guard::end();
	}

	public function test_r3_2_hooks_added_or_removed_are_undone(): void {
		$GLOBALS['wp_filter'] = array(
			'init' => (object) array( 'callbacks' => array( 10 => array( 'a' => array( 'function' => 'strlen', 'accepted_args' => 1 ) ) ) ),
		);
		$before = RWGC_Agent_Write_Guard::hooks_snapshot();
		$GLOBALS['wp_filter']['shutdown'] = (object) array( 'callbacks' => array( 10 => array( 'evil' => array( 'function' => 'strrev', 'accepted_args' => 1 ) ) ) );
		unset( $GLOBALS['wp_filter']['init']->callbacks[10]['a'] );
		$removed = array();
		$added   = array();
		RWGC_Agent_Write_Guard::set_hook_ops(
			static function ( $hook, $fn, $prio, $args ) use ( &$added ) {
				$added[] = array( $hook, $fn, $prio, $args );
			},
			static function ( $hook, $fn, $prio ) use ( &$removed ) {
				$removed[] = array( $hook, $fn, $prio );
			}
		);
		$changes = RWGC_Agent_Write_Guard::hooks_restore( $before );
		$this->assertSame( array( 'added:shutdown', 'removed:init' ), $changes );
		$this->assertSame( array( array( 'shutdown', 'strrev', 10 ) ), $removed, 'the deferred callback is removed' );
		$this->assertSame( array( array( 'init', 'strlen', 10, 1 ) ), $added, 'the removed callback is put back' );
		RWGC_Agent_Write_Guard::set_hook_ops( null, null );
		unset( $GLOBALS['wp_filter'] );
	}

	public function test_multisite_table_names_are_matched_exactly(): void {
		$ctx = array( 'postmeta' => 'wp_2_postmeta', 'allowed' => array( 7 ) );
		$this->assertNotNull( RWGC_Agent_Write_Guard::refusal( "UPDATE wp_2_posts SET post_status='publish' WHERE ID = 7", 'apply', 'wp_2_posts', $ctx ) );
		$this->assertNull( RWGC_Agent_Write_Guard::refusal( "UPDATE wp_2_postsx SET post_status='publish'", 'apply', 'wp_2_posts', $ctx ) );
		$this->assertNotNull( RWGC_Agent_Write_Guard::refusal( "UPDATE mydb.wp_2_posts SET post_status='draft' WHERE ID = 7", 'apply', 'wp_2_posts', $ctx ), 'database-qualified names are not a $wpdb shape' );
	}
}
