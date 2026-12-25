<?php
/**
 * RG-102 R2-1/R2-2/R2-3: the SQL guard refuses every statement that could
 * leave a post live during an agent write, and lets Core's own draft write
 * (as $wpdb produces it) through.
 *
 * @package ReactWoo_Geo_Core
 */

use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/includes/agent/class-rwgc-agent-write-guard.php';

/**
 * @covers RWGC_Agent_Write_Guard
 */
class RWGC_AgentWriteGuardTest extends TestCase {

	private function apply( string $sql ): ?string {
		return RWGC_Agent_Write_Guard::refusal( $sql, 'apply', 'wp_posts' );
	}

	private function prepare( string $sql ): ?string {
		return RWGC_Agent_Write_Guard::refusal( $sql, 'prepare', 'wp_posts' );
	}

	public function test_core_draft_writes_as_wpdb_builds_them_are_allowed(): void {
		$allowed = array(
			"INSERT INTO `wp_posts` (`post_author`, `post_date`, `post_content`, `post_title`, `post_status`, `post_type`) VALUES (3, '2026-12-25 10:00:00', 'It\\'s \\'publish\\' day', 'publish', 'draft', 'rwgc_visibility_rule')",
			"UPDATE `wp_posts` SET `post_title` = 'Rule', `post_status` = 'draft', `post_content` = 'post_status = \\'publish\\'' WHERE `ID` = 7",
			"INSERT INTO `wp_posts` (`post_status`, `post_type`, `post_parent`) VALUES ('inherit', 'revision', 7)",
			"UPDATE `wp_posts` SET `comment_count` = 0 WHERE `ID` = 7",
			"UPDATE `wp_posts` SET `post_name` = 'rule' WHERE `ID` = 7 AND `post_status` = 'publish'",
			"INSERT INTO `wp_postmeta` (`post_id`, `meta_key`, `meta_value`) VALUES (7, 'rwgc_rule_json', 'publish')",
			"UPDATE `wp_options` SET `option_value` = 'publish' WHERE `option_name` = 'x'",
			"DELETE FROM `wp_postmeta` WHERE `post_id` = 7",
			"SELECT * FROM `wp_posts` WHERE `ID` = 7",
			'START TRANSACTION',
			'COMMIT',
		);
		foreach ( $allowed as $sql ) {
			$this->assertNull( $this->apply( $sql ), $sql );
		}
	}

	public function test_every_publish_path_through_sql_is_refused_during_apply(): void {
		$refused = array(
			// wp_publish_post().
			"UPDATE `wp_posts` SET `post_status` = 'publish' WHERE `ID` = 7",
			"UPDATE wp_posts SET post_status = \"future\" WHERE ID = 7",
			"update WP_POSTS set POST_STATUS='private' where id=7",
			"UPDATE wp_posts p SET p.post_status = 'publish' WHERE p.ID = 7",
			"UPDATE wp_posts SET post_status = CONCAT('pub', 'lish') WHERE ID = 7",
			"UPDATE wp_posts SET post_status = @s WHERE ID = 7",
			"UPDATE wp_posts SET post_status=(SELECT 'publish') WHERE ID = 7",
			"UPDATE wp_posts /* hi */ SET post_status = 'publish' -- x\n WHERE ID = 7",
			"UPDATE wp_postmeta m JOIN wp_posts p ON p.ID = m.post_id SET p.post_status = 'publish'",
			// New live posts (the column defaults to publish).
			"INSERT INTO `wp_posts` (`post_title`, `post_status`) VALUES ('x', 'publish')",
			"INSERT INTO `wp_posts` (`post_title`, `post_type`) VALUES ('x', 'page')",
			"INSERT INTO wp_posts SET post_title = 'x'",
			"INSERT INTO wp_posts SET post_status = 'future', post_title = 'x'",
			"INSERT INTO wp_posts (post_title, post_status) VALUES ('a', 'draft'), ('b', 'publish')",
			"INSERT INTO wp_posts (post_title, post_status) VALUES ('a', LOWER('PUBLISH'))",
			"INSERT INTO wp_posts (post_title, post_status) SELECT post_title, 'publish' FROM wp_posts",
			"INSERT INTO wp_posts (ID, post_status) VALUES (7, 'draft') ON DUPLICATE KEY UPDATE post_status = 'publish'",
			"REPLACE INTO wp_posts (ID, post_status) VALUES (7, 'publish')",
			// Unchecked SQL.
			"SET @q = 'UPDATE wp_posts SET post_status=\\'publish\\''",
			'PREPARE s FROM @q',
			'EXECUTE s',
			'CALL publish_everything()',
			'ALTER TABLE wp_posts ALTER post_status SET DEFAULT \'publish\'',
			"UPDATE wp_posts SET post_title = 'x'; UPDATE wp_posts SET post_status = 'publish'",
			"UPDATE wp_posts SET post_status = 'publish", // Unterminated.
		);
		foreach ( $refused as $sql ) {
			$this->assertNotNull( $this->apply( $sql ), $sql );
		}
	}

	public function test_prepare_allows_reads_only(): void {
		$this->assertNull( $this->prepare( 'SELECT ID FROM wp_posts' ) );
		$this->assertNull( $this->prepare( '  (SELECT 1)' ) );
		$this->assertNull( $this->prepare( 'SHOW TABLES' ) );
		foreach ( array( "INSERT INTO wp_options VALUES ('a','b')", 'UPDATE wp_postmeta SET meta_value = 1', 'DELETE FROM wp_posts', 'START TRANSACTION', "SELECT * FROM wp_users INTO OUTFILE '/tmp/x'" ) as $sql ) {
			$this->assertNotNull( $this->prepare( $sql ), $sql );
		}
	}

	public function test_filter_refuses_by_returning_empty_and_records_why(): void {
		RWGC_Agent_Write_Guard::set_posts_table( 'wp_posts' );
		RWGC_Agent_Write_Guard::begin( 'apply' );
		$this->assertSame( '', RWGC_Agent_Write_Guard::filter_query( "UPDATE wp_posts SET post_status = 'publish' WHERE ID = 1" ) );
		$this->assertSame( 'SELECT 1', RWGC_Agent_Write_Guard::filter_query( 'SELECT 1' ) );
		$this->assertSame( array( 'posts_update_status' ), RWGC_Agent_Write_Guard::blocked() );
		RWGC_Agent_Write_Guard::end();
		RWGC_Agent_Write_Guard::set_posts_table( null );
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

	public function test_multisite_table_names_are_matched_exactly(): void {
		$this->assertNotNull( RWGC_Agent_Write_Guard::refusal( "UPDATE wp_2_posts SET post_status='publish'", 'apply', 'wp_2_posts' ) );
		$this->assertNull( RWGC_Agent_Write_Guard::refusal( "UPDATE wp_2_postsx SET post_status='publish'", 'apply', 'wp_2_posts' ) );
		$this->assertNotNull( RWGC_Agent_Write_Guard::refusal( "UPDATE mydb.wp_2_posts SET post_status='publish'", 'apply', 'wp_2_posts' ) );
	}

	public function test_r3_sql_parser_bypasses_are_refused(): void {
		$apply = array(
			"UPDATE wp_posts SET menu_order = menu_order--1, post_status = 'publish' WHERE ID = 269",
			"UPDATE wp_posts SET menu_order = (SELECT 0 FROM DUAL WHERE 1), post_status = 'publish' WHERE ID = 272",
			"UPDATE wp_posts, (SELECT 1 AS one FROM DUAL WHERE 1) d SET wp_posts.post_status = 'publish' WHERE wp_posts.ID = 275",
			"UPDATE wp_posts SET menu_order = 0 /*!, post_status = 'publish' */ WHERE ID = 278",
			"/*!UPDATE wp_posts SET post_status = 'publish' WHERE ID = 190 OR ID IN */ (SELECT 0)",
			"/*M!UPDATE wp_posts SET post_status = 'publish' WHERE ID = 193 OR ID IN */ (SELECT 0)",
			"/*!50000 UPDATE wp_posts SET post_status = 'publish' WHERE ID = 281 */",
		);
		foreach ( $apply as $sql ) {
			$this->assertNotNull( $this->apply( $sql ), $sql );
			$this->assertNotNull( $this->prepare( $sql ), 'prepare: ' . $sql );
		}
		$this->assertSame( 'executable_comment', $this->prepare( "/*!UPDATE wp_posts SET post_status = 'publish' WHERE ID = 190 OR ID IN */ (SELECT 0)" ) );
		$this->assertSame( 'executable_comment', $this->apply( "UPDATE wp_posts SET menu_order = 0 /*!, post_status = 'publish' */ WHERE ID = 278" ) );
		$parsed = RWGC_Agent_Write_Guard::skeleton( 'UPDATE wp_posts SET menu_order = menu_order--1, post_status = \'publish\' WHERE ID = 269' );
		$this->assertNotNull( $parsed );
		$this->assertStringContainsString( 'post_status', $parsed[0] );
		$this->assertStringContainsString( '--1', $parsed[0] );
	}

	public function test_r3_live_post_sql_content_delete_and_meta_are_refused_during_apply(): void {
		$live = array( 50 );
		$this->assertSame( 'live_post_sql', RWGC_Agent_Write_Guard::refusal( "UPDATE wp_posts SET post_content = 'QA3 HACKED' WHERE ID = 50", 'apply', 'wp_posts', $live, 'wp_postmeta' ) );
		$this->assertSame( 'posts_delete', RWGC_Agent_Write_Guard::refusal( 'DELETE FROM wp_posts WHERE ID = 50', 'apply', 'wp_posts', $live, 'wp_postmeta' ) );
		$this->assertSame( 'live_meta_sql', RWGC_Agent_Write_Guard::refusal( "INSERT INTO wp_postmeta (post_id, meta_key, meta_value) VALUES (50, 'hack', '1')", 'apply', 'wp_posts', $live, 'wp_postmeta' ) );
		$this->assertSame( 'live_meta_sql', RWGC_Agent_Write_Guard::refusal( "UPDATE wp_postmeta SET meta_value = 'x' WHERE post_id = 50", 'apply', 'wp_posts', $live, 'wp_postmeta' ) );
		$this->assertSame( 'live_meta_sql', RWGC_Agent_Write_Guard::refusal( 'DELETE FROM wp_postmeta WHERE post_id = 50', 'apply', 'wp_posts', $live, 'wp_postmeta' ) );
		$this->assertNull( RWGC_Agent_Write_Guard::refusal( "UPDATE wp_posts SET post_title = 'Rule', post_status = 'draft' WHERE ID = 7", 'apply', 'wp_posts', $live, 'wp_postmeta' ) );
		$this->assertNull( RWGC_Agent_Write_Guard::refusal( "INSERT INTO wp_postmeta (post_id, meta_key, meta_value) VALUES (7, 'rwgc_rule_json', 'x')", 'apply', 'wp_posts', $live, 'wp_postmeta' ) );
	}

	public function test_r3_hold_phase_still_refuses_publication_sql(): void {
		RWGC_Agent_Write_Guard::set_posts_table( 'wp_posts' );
		RWGC_Agent_Write_Guard::begin( 'apply', array( 50 ) );
		RWGC_Agent_Write_Guard::arm_hold();
		$this->assertSame( 'hold', RWGC_Agent_Write_Guard::phase() );
		$this->assertSame( '', RWGC_Agent_Write_Guard::filter_query( "UPDATE wp_posts SET post_status = 'publish' WHERE ID = 7" ) );
		RWGC_Agent_Write_Guard::release_hold();
		$sql = "UPDATE wp_posts SET post_status = 'publish' WHERE ID = 7";
		$this->assertSame( $sql, RWGC_Agent_Write_Guard::filter_query( $sql ) );
		RWGC_Agent_Write_Guard::reset();
		RWGC_Agent_Write_Guard::set_posts_table( null );
	}

	public function test_live_post_transition_away_from_publish_throws(): void {
		RWGC_Agent_Write_Guard::begin( 'apply', array( 50 ) );
		$thrown = false;
		try {
			RWGC_Agent_Write_Guard::on_transition( 'draft', 'publish', (object) array( 'ID' => 50 ) );
		} catch ( RWGC_Agent_Publish_Prevented $e ) {
			$thrown = true;
		}
		$this->assertTrue( $thrown );
		$this->assertSame( array( 'live_transition' ), RWGC_Agent_Write_Guard::blocked() );
		RWGC_Agent_Write_Guard::reset();
	}
}
