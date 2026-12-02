<?php
/**
 * Change capture for incremental builds.
 *
 * @package Glaciate
 */

namespace Glaciate\Tests\Integration\Deps;

use Glaciate\Deps\ChangeListener;
use Glaciate\Storage\ChangeRepository;
use Glaciate\Support\Settings;

final class ChangeListenerTest extends \WP_UnitTestCase {

	/** @var ChangeListener */
	private $listener;

	public function set_up(): void {
		parent::set_up();
		( new ChangeRepository() )->flush();
		$this->listener = new ChangeListener();
		$this->listener->register();
	}

	public function tear_down(): void {
		remove_all_actions( 'glaciate_changes_recorded' );
		parent::tear_down();
	}

	private function changes(): array {
		static $build = 999;
		$this->listener->flush();
		$out = array();
		foreach ( ( new ChangeRepository() )->claim( ++$build ) as $c ) {
			$out[ $c['object_type'] . ':' . $c['object_key'] ] = $c['payload'];
		}
		return $out;
	}

	public function test_publishing_a_post_records_its_url(): void {
		$id      = self::factory()->post->create( array( 'post_name' => 'fresh' ) );
		$changes = $this->changes();
		$this->assertArrayHasKey( "post:{$id}", $changes );
		$this->assertSame( array( get_permalink( $id ) ), $changes[ "post:{$id}" ]['urls'] );
	}

	public function test_slug_change_keeps_old_and_new_urls_and_names(): void {
		$id = self::factory()->post->create( array( 'post_name' => 'before' ) );
		$this->changes();
		$old = get_permalink( $id );
		wp_update_post(
			array(
				'ID'        => $id,
				'post_name' => 'after',
			)
		);
		$p = $this->changes()[ "post:{$id}" ];
		$this->assertContains( $old, $p['urls'] );
		$this->assertContains( get_permalink( $id ), $p['urls'] );
		$this->assertEqualSets( array( 'before', 'after' ), $p['names'] );
	}

	public function test_category_move_keeps_both_terms(): void {
		$a  = self::factory()->category->create();
		$b  = self::factory()->category->create();
		$id = self::factory()->post->create( array( 'post_category' => array( $a ) ) );
		$this->changes();
		wp_set_post_categories( $id, array( $b ) );
		$p = $this->changes()[ "post:{$id}" ];
		$this->assertContains( (int) get_term( $a )->term_taxonomy_id, $p['tt'] );
		$this->assertContains( (int) get_term( $b )->term_taxonomy_id, $p['tt'] );
	}

	public function test_editing_content_records_no_term_changes(): void {
		$cat = self::factory()->category->create();
		$tag = self::factory()->tag->create();
		$id  = self::factory()->post->create(
			array(
				'post_category' => array( $cat ),
				'tags_input'    => array( $tag ),
			)
		);
		$this->changes();
		wp_update_post(
			array(
				'ID'           => $id,
				'post_content' => 'Edited.',
			)
		);
		$changes = $this->changes();
		$this->assertArrayHasKey( "post:{$id}", $changes );
		$this->assertSame( array( "post:{$id}" ), array_keys( $changes ), 'Recounting unchanged terms is not a change.' );
		$this->assertSame( array(), array_values( array_intersect( \Glaciate\Deps\QuerySignature::FIELDS, $changes[ "post:{$id}" ]['moved'] ) ) );
	}

	public function test_moved_fields_are_recorded(): void {
		$cat = self::factory()->category->create();
		$id  = self::factory()->post->create();
		$this->changes();
		wp_update_post(
			array(
				'ID'         => $id,
				'post_title' => 'Renamed',
			)
		);
		$this->assertContains( 'titles', $this->changes()[ "post:{$id}" ]['moved'] );

		wp_set_post_categories( $id, array( $cat ), true );
		$this->assertContains( 'tt', $this->changes()[ "post:{$id}" ]['moved'], 'Adding a term moves the terms even though "before" already lists them.' );

		update_post_meta( $id, 'featured', '1' );
		$this->assertContains( 'meta', $this->changes()[ "post:{$id}" ]['moved'] );

		$new = self::factory()->post->create();
		$this->assertArrayNotHasKey( 'moved', $this->changes()[ "post:{$new}" ], 'A new post has no "before".' );
	}

	public function test_a_term_count_that_moves_records_a_term_list_change(): void {
		$cat = self::factory()->category->create();
		$this->changes();
		$id      = self::factory()->post->create( array( 'post_category' => array( $cat ) ) );
		$changes = $this->changes();
		$this->assertArrayHasKey( "post:{$id}", $changes );
		$this->assertArrayHasKey( 'term_count:category', $changes );
		$this->assertArrayNotHasKey( "term:{$cat}", $changes, 'The term itself is unchanged.' );
	}

	public function test_unpublishing_keeps_publish_status_in_snapshot(): void {
		$id = self::factory()->post->create();
		$this->changes();
		wp_update_post(
			array(
				'ID'          => $id,
				'post_status' => 'draft',
			)
		);
		$this->assertEqualSets( array( 'publish', 'draft' ), $this->changes()[ "post:{$id}" ]['statuses'] );
	}

	public function test_draft_edits_are_ignored(): void {
		$id = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		wp_update_post(
			array(
				'ID'         => $id,
				'post_title' => 'Still a draft',
			)
		);
		$this->assertArrayNotHasKey( "post:{$id}", $this->changes() );
	}

	public function test_deleted_post_is_recorded_with_old_url(): void {
		$id  = self::factory()->post->create();
		$url = get_permalink( $id );
		$this->changes();
		wp_delete_post( $id, true );
		$p = $this->changes()[ "post:{$id}" ];
		$this->assertContains( $url, $p['urls'] );
	}

	public function test_a_post_republished_and_deleted_before_a_flush_keeps_its_published_state(): void {
		$id = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		$this->changes();
		wp_update_post(
			array(
				'ID'          => $id,
				'post_status' => 'publish',
			)
		);
		$url = get_permalink( $id );
		wp_delete_post( $id, true );
		$changes = $this->changes();
		$this->assertArrayHasKey( "post:{$id}", $changes, 'The post was public between the two edits.' );
		$this->assertContains( 'publish', $changes[ "post:{$id}" ]['statuses'] );
		$this->assertContains( $url, $changes[ "post:{$id}" ]['urls'] );
	}

	public function test_scheduled_post_going_live_is_recorded(): void {
		$id = self::factory()->post->create(
			array(
				'post_status' => 'future',
				'post_date'   => gmdate( 'Y-m-d H:i:s', time() + 3600 ),
			)
		);
		$this->changes();
		wp_publish_post( $id );
		$p = $this->changes()[ "post:{$id}" ];
		$this->assertContains( 'publish', $p['statuses'] );
		$this->assertContains( 'future', $p['statuses'] );
	}

	public function test_ignored_meta_keys_do_not_record(): void {
		$id = self::factory()->post->create();
		$this->changes();
		update_post_meta( $id, '_edit_lock', time() . ':1' );
		$this->assertArrayNotHasKey( "post:{$id}", $this->changes() );
		update_post_meta( $id, 'subtitle', 'x' );
		$this->assertArrayHasKey( "post:{$id}", $this->changes() );
	}

	public function test_term_edit_records_old_and_new_link(): void {
		$cat = self::factory()->category->create( array( 'slug' => 'old-cat' ) );
		$this->changes();
		$old = get_term_link( $cat );
		wp_update_term( $cat, 'category', array( 'slug' => 'new-cat' ) );
		$t = $this->changes()[ "term:{$cat}" ];
		$this->assertSame( 'category', $t['taxonomy'] );
		$this->assertContains( $old, $t['urls'] );
		$this->assertContains( get_term_link( $cat ), $t['urls'] );
	}

	public function test_options(): void {
		update_option( 'blogdescription', 'New tagline' );
		update_option( 'permalink_structure', '/%postname%/' );
		set_transient( 'noise', 1 );
		update_option( 'cron', array() );
		$changes = $this->changes();
		$this->assertArrayHasKey( 'option:blogdescription', $changes );
		$this->assertArrayHasKey( 'full:option:permalink_structure', $changes );
		$this->assertArrayNotHasKey( 'option:cron', $changes );
		$this->assertEmpty( preg_grep( '/transient/', array_keys( $changes ) ) );
	}

	public function test_saving_settings_that_change_the_output_records_a_full_change(): void {
		Settings::update( array( 'exclude' => array( '/a/' ) ) );
		$this->changes();

		Settings::update( array( 'exclude' => array( '/a/', '/sample-page/' ) ) );
		$this->assertArrayHasKey( 'full:option:' . Settings::OPTION, $this->changes() );

		Settings::update( array( 'feeds' => 'none' ) );
		$this->assertArrayHasKey( 'full:option:' . Settings::OPTION, $this->changes() );
	}

	public function test_saving_unchanged_or_schedule_only_settings_records_no_full_change(): void {
		Settings::update( array( 'exclude' => array( '/a/' ) ) );
		$this->changes();

		Settings::update( array() );
		Settings::update(
			array(
				'publish_mode' => 'manual',
				'concurrency'  => 2,
			)
		);
		$this->assertArrayNotHasKey( 'full:option:' . Settings::OPTION, $this->changes() );
	}

	public function test_first_settings_save_records_a_full_change(): void {
		delete_option( Settings::OPTION );
		$this->changes();

		Settings::update( array( 'exclude' => array( '/sample-page/' ) ) );
		$this->assertArrayHasKey( 'full:option:' . Settings::OPTION, $this->changes() );
	}

	public function test_user_profile_change_records_author_urls(): void {
		$this->set_permalink_structure( '/%postname%/' );
		$user = self::factory()->user->create( array( 'user_nicename' => 'old-name' ) );
		self::factory()->post->create( array( 'post_author' => $user ) );
		$this->changes();
		wp_update_user(
			array(
				'ID'            => $user,
				'user_nicename' => 'new-name',
			)
		);
		$u = $this->changes()[ "user:{$user}" ];
		$this->assertNotEmpty( preg_grep( '#/old-name/?$#', $u['urls'] ) );
		$this->assertNotEmpty( preg_grep( '#/new-name/?$#', $u['urls'] ) );
	}

	public function test_accounts_without_posts_record_no_author_url(): void {
		$this->set_permalink_structure( '/%postname%/' );
		$user    = self::factory()->user->create(
			array(
				'role'          => 'subscriber',
				'user_nicename' => 'new-member',
			)
		);
		$changes = $this->changes();
		$this->assertArrayHasKey( "user:{$user}", $changes, 'The user change is still recorded, for pages that show the user.' );
		$this->assertSame( array(), $changes[ "user:{$user}" ]['urls'], 'Registering records no author archive.' );

		wp_update_user(
			array(
				'ID'           => $user,
				'display_name' => 'New Member',
				'description'  => 'Hello',
			)
		);
		$this->assertSame( array(), $this->changes()[ "user:{$user}" ]['urls'], 'Editing the profile records no author archive.' );

		// Drafts, private posts and pages don't give an author archive anything to list.
		self::factory()->post->create(
			array(
				'post_author' => $user,
				'post_status' => 'draft',
			)
		);
		self::factory()->post->create(
			array(
				'post_author' => $user,
				'post_status' => 'private',
			)
		);
		self::factory()->post->create(
			array(
				'post_author' => $user,
				'post_type'   => 'page',
			)
		);
		$this->changes();
		wp_update_user(
			array(
				'ID'           => $user,
				'display_name' => 'Still No Posts',
			)
		);
		$this->assertSame( array(), $this->changes()[ "user:{$user}" ]['urls'] );
	}

	public function test_author_who_lost_the_last_post_records_no_author_url(): void {
		$this->set_permalink_structure( '/%postname%/' );
		$user = self::factory()->user->create( array( 'role' => 'author' ) );
		$post = self::factory()->post->create( array( 'post_author' => $user ) );
		$this->changes();
		wp_trash_post( $post );
		$this->changes();

		wp_update_user(
			array(
				'ID'           => $user,
				'display_name' => 'Former Writer',
			)
		);
		$this->assertSame( array(), $this->changes()[ "user:{$user}" ]['urls'] );
	}

	public function test_deleting_an_author_keeps_the_archive_url_to_unpublish(): void {
		require_once ABSPATH . 'wp-admin/includes/user.php';
		$this->set_permalink_structure( '/%postname%/' );
		$heir = self::factory()->user->create( array( 'role' => 'author' ) );
		$user = self::factory()->user->create(
			array(
				'role'          => 'author',
				'user_nicename' => 'leaving',
			)
		);
		self::factory()->post->create( array( 'post_author' => $user ) );
		$archive = get_author_posts_url( $user );
		$this->changes();

		// Reassigning posts to another user fires no post hooks: the archive is reached only through the user change.
		wp_delete_user( $user, $heir );
		$this->assertContains( $archive, $this->changes()[ "user:{$user}" ]['urls'] );
	}

	public function test_a_first_post_records_its_author_archive(): void {
		$this->set_permalink_structure( '/%postname%/' );
		$user = self::factory()->user->create( array( 'role' => 'author' ) );
		$this->changes();

		$id = self::factory()->post->create( array( 'post_author' => $user ) );
		$this->assertContains( get_author_posts_url( $user ), $this->changes()[ "post:{$id}" ]['urls'] );

		// An edit that can't change who has posts adds nothing: a published archive is reached through its query.
		wp_update_post(
			array(
				'ID'           => $id,
				'post_content' => 'Edited',
			)
		);
		$this->assertSame( array( get_permalink( $id ) ), $this->changes()[ "post:{$id}" ]['urls'] );

		// Moving the post to an author without other posts records the new author's archive, not the old one's.
		$other = self::factory()->user->create( array( 'role' => 'author' ) );
		$this->changes();
		wp_update_post(
			array(
				'ID'          => $id,
				'post_author' => $other,
			)
		);
		$urls = $this->changes()[ "post:{$id}" ]['urls'];
		$this->assertContains( get_author_posts_url( $other ), $urls );
		$this->assertNotContains( get_author_posts_url( $user ), $urls );

		// Pages are not listed on author archives.
		$page = self::factory()->post->create(
			array(
				'post_author' => $user,
				'post_type'   => 'page',
			)
		);
		$this->assertSame( array( get_permalink( $page ) ), $this->changes()[ "post:{$page}" ]['urls'] );
	}

	public function test_comment_approval_touches_post(): void {
		$id      = self::factory()->post->create();
		$comment = self::factory()->comment->create(
			array(
				'comment_post_ID'  => $id,
				'comment_approved' => 0,
			)
		);
		$this->changes();
		wp_set_comment_status( $comment, 'approve' );
		$changes = $this->changes();
		$this->assertArrayHasKey( "post:{$id}", $changes );
		$this->assertArrayHasKey( "comment:{$comment}", $changes );
	}

	/**
	 * A comment on an already recorded post, with the changes so far flushed.
	 *
	 * @param int|string $approved comment_approved value.
	 * @return int[] Post ID, comment ID.
	 */
	private function comment_on_post( $approved ): array {
		$id      = self::factory()->post->create();
		$comment = self::factory()->comment->create(
			array(
				'comment_post_ID'  => $id,
				'comment_approved' => $approved,
			)
		);
		$this->changes();
		return array( $id, $comment );
	}

	public function test_a_held_or_spam_comment_records_nothing(): void {
		$id = self::factory()->post->create();
		$this->changes();
		$recorded = 0;
		add_action(
			'glaciate_changes_recorded',
			function () use ( &$recorded ) {
				++$recorded;
			}
		);
		foreach ( array( 0, 'spam', 'trash' ) as $approved ) {
			self::factory()->comment->create(
				array(
					'comment_post_ID'  => $id,
					'comment_approved' => $approved,
				)
			);
		}
		$this->assertSame( array(), $this->changes() );
		$this->assertSame( 0, $recorded );
	}

	public function test_moderating_a_held_comment_without_approving_it_records_nothing(): void {
		list( , $comment ) = $this->comment_on_post( 0 );
		wp_update_comment(
			array(
				'comment_ID'      => $comment,
				'comment_content' => 'Edited while held',
			)
		);
		wp_spam_comment( $comment );
		wp_unspam_comment( $comment );
		wp_trash_comment( $comment );
		wp_untrash_comment( $comment );
		wp_delete_comment( $comment, true );
		$this->assertSame( array(), $this->changes() );
	}

	public function test_an_approved_comment_records_the_comment_and_its_post(): void {
		$id      = self::factory()->post->create();
		$comment = self::factory()->comment->create(
			array(
				'comment_post_ID'  => $id,
				'comment_approved' => 1,
			)
		);
		$changes = $this->changes();
		$this->assertArrayHasKey( "post:{$id}", $changes );
		$this->assertArrayHasKey( "comment:{$comment}", $changes );
	}

	public function test_editing_an_approved_comment_records_it(): void {
		list( $id, $comment ) = $this->comment_on_post( 1 );
		wp_update_comment(
			array(
				'comment_ID'      => $comment,
				'comment_content' => 'Corrected',
			)
		);
		$changes = $this->changes();
		$this->assertArrayHasKey( "post:{$id}", $changes );
		$this->assertArrayHasKey( "comment:{$comment}", $changes );
	}

	/**
	 * Ways an approved comment leaves the public site.
	 *
	 * @return array<string,array{callable}>
	 */
	public function provide_unpublishing(): array {
		return array(
			'unapproved'            => array(
				function ( $comment ) {
					wp_set_comment_status( $comment, 'hold' );
				},
			),
			'unapproved by an edit' => array(
				function ( $comment ) {
					wp_update_comment(
						array(
							'comment_ID'       => $comment,
							'comment_approved' => 0,
						)
					);
				},
			),
			'marked as spam'        => array(
				function ( $comment ) {
					wp_spam_comment( $comment );
				},
			),
			'trashed'               => array(
				function ( $comment ) {
					wp_trash_comment( $comment );
				},
			),
			'deleted'               => array(
				function ( $comment ) {
					wp_delete_comment( $comment, true );
				},
			),
		);
	}

	/**
	 * @dataProvider provide_unpublishing
	 *
	 * @param callable $change Takes the comment ID.
	 */
	public function test_an_approved_comment_leaving_the_site_records_it( callable $change ): void {
		list( $id, $comment ) = $this->comment_on_post( 1 );
		$change( $comment );
		$changes = $this->changes();
		$this->assertArrayHasKey( "post:{$id}", $changes );
		$this->assertArrayHasKey( "comment:{$comment}", $changes );
	}

	public function test_restoring_a_trashed_approved_comment_records_it(): void {
		list( $id, $comment ) = $this->comment_on_post( 1 );
		wp_trash_comment( $comment );
		$this->changes();
		wp_untrash_comment( $comment );
		$changes = $this->changes();
		$this->assertSame( '1', get_comment( $comment )->comment_approved );
		$this->assertArrayHasKey( "post:{$id}", $changes );
		$this->assertArrayHasKey( "comment:{$comment}", $changes );
	}

	public function test_deleting_a_trashed_comment_records_nothing(): void {
		list( , $comment ) = $this->comment_on_post( 1 );
		wp_trash_comment( $comment );
		$this->changes();
		wp_delete_comment( $comment, true );
		$this->assertSame( array(), $this->changes() );
	}

	public function test_moving_a_page_records_descendants_old_and_new_urls(): void {
		$this->set_permalink_structure( '/%postname%/' );
		$a     = self::factory()->post->create(
			array(
				'post_type' => 'page',
				'post_name' => 'a',
			)
		);
		$b     = self::factory()->post->create(
			array(
				'post_type' => 'page',
				'post_name' => 'b',
			)
		);
		$child = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_name'   => 'child',
				'post_parent' => $a,
			)
		);
		$grand = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_name'   => 'grand',
				'post_parent' => $child,
			)
		);
		$this->changes();
		$old = get_permalink( $grand );

		wp_update_post(
			array(
				'ID'          => $child,
				'post_parent' => $b,
			)
		);
		$changes = $this->changes();

		$this->assertArrayHasKey( "post:{$grand}", $changes );
		$this->assertContains( $old, $changes[ "post:{$grand}" ]['urls'] );
		$this->assertContains( get_permalink( $grand ), $changes[ "post:{$grand}" ]['urls'] );
	}

	public function test_deleting_an_ancestor_page_records_descendants_old_and_new_urls(): void {
		$this->set_permalink_structure( '/%postname%/' );
		$a = self::factory()->post->create(
			array(
				'post_type' => 'page',
				'post_name' => 'top',
			)
		);
		// A draft in the middle of the tree still puts its slug in the published leaf's address.
		$b = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_name'   => 'mid',
				'post_parent' => $a,
				'post_status' => 'draft',
			)
		);
		$c = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_name'   => 'low',
				'post_parent' => $b,
			)
		);
		$d = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_name'   => 'leaf',
				'post_parent' => $c,
			)
		);
		$this->changes();
		$old = get_permalink( $d );
		$this->assertStringContainsString( '/top/mid/low/leaf/', $old );

		wp_delete_post( $a, true );
		$changes = $this->changes();

		$this->assertArrayHasKey( "post:{$d}", $changes );
		$this->assertContains( $old, $changes[ "post:{$d}" ]['urls'] );
		$this->assertContains( get_permalink( $d ), $changes[ "post:{$d}" ]['urls'] );
		$this->assertStringNotContainsString( '/top/', get_permalink( $d ) );
	}

	public function test_renaming_a_parent_category_records_child_archives(): void {
		$this->set_permalink_structure( '/%postname%/' );
		create_initial_taxonomies();
		$parent = self::factory()->category->create( array( 'slug' => 'parent' ) );
		$child  = self::factory()->category->create(
			array(
				'slug'   => 'child',
				'parent' => $parent,
			)
		);
		$this->changes();
		$old = get_term_link( $child );
		$this->assertStringContainsString( '/parent/child/', $old );
		wp_update_term( $parent, 'category', array( 'slug' => 'renamed' ) );
		$changes = $this->changes();
		$this->assertContains( $old, $changes[ "term:{$child}" ]['urls'] );
		$this->assertContains( get_term_link( $child ), $changes[ "term:{$child}" ]['urls'] );
		$this->assertArrayNotHasKey( "full:term-in-permalinks:{$parent}", $changes );
	}

	public function test_category_in_permalinks_makes_slug_change_global(): void {
		$this->set_permalink_structure( '/%category%/%postname%/' );
		create_initial_taxonomies();
		$cat = self::factory()->category->create( array( 'slug' => 'topic' ) );
		$this->changes();
		wp_update_term( $cat, 'category', array( 'slug' => 'subject' ) );
		$changes = $this->changes();
		$this->assertArrayHasKey( "full:term-in-permalinks:{$cat}", $changes, wp_json_encode( $changes ) );
	}

	public function test_author_in_permalinks_makes_nicename_change_global(): void {
		$this->set_permalink_structure( '/%author%/%postname%/' );
		$user = self::factory()->user->create( array( 'user_nicename' => 'before' ) );
		self::factory()->post->create( array( 'post_author' => $user ) );
		$this->changes();
		wp_update_user(
			array(
				'ID'            => $user,
				'user_nicename' => 'after',
			)
		);
		$this->assertArrayHasKey( "full:author-in-permalinks:{$user}", $this->changes() );
	}

	public function test_muted_requests_record_nothing(): void {
		add_filter( 'glaciate_mute_changes', '__return_true' );
		self::factory()->post->create();
		update_option( 'blogdescription', 'Muted' );
		remove_filter( 'glaciate_mute_changes', '__return_true' );
		$this->assertSame( array(), $this->changes() );
	}

	public function test_revisions_are_ignored(): void {
		$id = self::factory()->post->create();
		$this->changes();
		$revision = wp_save_post_revision( $id );
		$this->assertIsInt( $revision );
		$this->assertArrayNotHasKey( "post:{$revision}", $this->changes() );
	}
}
