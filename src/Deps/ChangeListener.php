<?php
/**
 * Records content changes for incremental builds.
 *
 * @package Glaciate
 */

namespace Glaciate\Deps;

defined( 'ABSPATH' ) || exit;

use Glaciate\Crawl\Seeds;
use Glaciate\Render\Recorder;
use Glaciate\Storage\ChangeRepository;
use Glaciate\Support\Settings;

/**
 * Watches writes to posts, terms, users, comments and options, and records one change row per object at the end
 * of the request.
 *
 * Each post change carries a snapshot of everything the post was *before* and *after* the request (type, status,
 * author, parent, slug, terms, date, permalink). The invalidator matches recorded queries against both, so a post
 * that leaves a category rebuilds that category's pages as surely as a post that joins it.
 *
 * Nothing is recorded during render requests: a theme that updates a view counter while rendering must not
 * trigger an endless cycle of rebuilds.
 */
final class ChangeListener {

	/**
	 * Post IDs touched in this request => "before" snapshot (null for new posts).
	 *
	 * @var array<int,array<string,array<int,mixed>>|null>
	 */
	private $posts = array();

	/**
	 * Term IDs touched => array{taxonomy:string, urls:string[]}.
	 *
	 * @var array<int,array{taxonomy:string,urls:string[]}>
	 */
	private $terms = array();

	/**
	 * User IDs touched => URLs before the change.
	 *
	 * @var array<int,string[]>
	 */
	private $users = array();

	/**
	 * User IDs touched => whether the user had published posts when first touched (Seeds::author_has_posts()).
	 *
	 * @var array<int,bool>
	 */
	private $user_had_posts = array();

	/**
	 * Post IDs => fields known to have moved without showing in the before/after comparison (terms, meta).
	 *
	 * @var array<int,array<string,bool>>
	 */
	private $moved = array();

	/**
	 * Post IDs created in this request: their "before" (if any) was taken after they existed.
	 *
	 * @var array<int,bool>
	 */
	private $created = array();

	/**
	 * Term counts before a count update: term_taxonomy_id => count.
	 *
	 * @var array<int,int>
	 */
	private $counts = array();

	/**
	 * Option names changed.
	 *
	 * @var array<string,bool>
	 */
	private $options = array();

	/**
	 * Other changes: type => keys.
	 *
	 * @var array<string,array<string,bool>>
	 */
	private $other = array();

	/**
	 * Whether the shutdown flush is registered.
	 *
	 * @var bool
	 */
	private $flush_registered = false;

	/**
	 * Post types that never affect the public site.
	 *
	 * @var string[]
	 */
	const IGNORED_POST_TYPES = array( 'revision', 'customize_changeset', 'oembed_cache', 'user_request', 'scheduled-action', 'wp_font_face_cache' );

	/**
	 * Registers hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'pre_post_update', array( $this, 'before_post' ), 10, 1 );
		add_action( 'before_delete_post', array( $this, 'before_post' ), 10, 1 );
		add_action( 'wp_trash_post', array( $this, 'before_post' ), 10, 1 );
		add_action( 'transition_post_status', array( $this, 'post_transition' ), 10, 3 );
		add_action( 'wp_insert_post', array( $this, 'touch_post' ), 10, 1 );
		add_action( 'post_updated', array( $this, 'post_updated' ), 10, 3 );
		add_action( 'deleted_post', array( $this, 'touch_post' ), 10, 1 );
		add_action( 'add_attachment', array( $this, 'touch_post' ), 10, 1 );
		add_action( 'edit_attachment', array( $this, 'touch_post' ), 10, 1 );
		add_action( 'set_object_terms', array( $this, 'object_terms' ), 10, 6 );
		add_action( 'added_post_meta', array( $this, 'post_meta' ), 10, 3 );
		add_action( 'updated_post_meta', array( $this, 'post_meta' ), 10, 3 );
		add_action( 'deleted_post_meta', array( $this, 'post_meta' ), 10, 3 );
		add_action( 'wp_update_comment_count', array( $this, 'comment_count' ), 10, 3 );

		// Status changes, trash, spam and deletion all reach transition_comment_status (with the old status), so
		// wp_set_comment_status, trashed_comment, spammed_comment and deleted_comment need no handler of their own.
		add_action( 'wp_insert_comment', array( $this, 'comment' ), 10, 1 );
		add_action( 'edit_comment', array( $this, 'comment' ), 10, 1 );
		add_action( 'transition_comment_status', array( $this, 'comment_transition' ), 10, 3 );

		add_action( 'edit_terms', array( $this, 'before_term' ), 10, 2 );
		add_action( 'pre_delete_term', array( $this, 'before_term' ), 10, 2 );
		add_action( 'created_term', array( $this, 'term' ), 10, 3 );
		add_action( 'edited_term', array( $this, 'term' ), 10, 3 );
		add_action( 'delete_term', array( $this, 'term' ), 10, 3 );
		add_action( 'edit_term_taxonomy', array( $this, 'before_term_taxonomy' ), 10, 1 );
		add_action( 'edited_term_taxonomy', array( $this, 'term_taxonomy' ), 10, 2 );
		add_action( 'added_term_meta', array( $this, 'term_meta' ), 10, 2 );
		add_action( 'updated_term_meta', array( $this, 'term_meta' ), 10, 2 );
		add_action( 'deleted_term_meta', array( $this, 'term_meta' ), 10, 2 );

		add_action( 'profile_update', array( $this, 'user_updated' ), 10, 2 );
		add_action( 'user_register', array( $this, 'touch_user' ), 10, 1 );
		add_action( 'delete_user', array( $this, 'touch_user' ), 10, 1 );
		add_action( 'updated_user_meta', array( $this, 'user_meta' ), 10, 3 );
		add_action( 'added_user_meta', array( $this, 'user_meta' ), 10, 3 );

		add_action( 'updated_option', array( $this, 'option' ), 10, 1 );
		add_action( 'added_option', array( $this, 'option' ), 10, 1 );
		add_action( 'deleted_option', array( $this, 'option' ), 10, 1 );
		add_action( 'update_option_' . Settings::OPTION, array( $this, 'settings_updated' ), 10, 2 );
		add_action( 'add_option_' . Settings::OPTION, array( $this, 'settings_added' ), 10, 2 );

		add_action( 'upgrader_process_complete', array( $this, 'full' ), 10, 0 );
		add_action( 'switch_theme', array( $this, 'full' ), 10, 0 );
	}

	/**
	 * True when changes must not be recorded in this request.
	 *
	 * @return bool
	 */
	private function muted(): bool {
		/**
		 * Filters whether content changes in the current request are ignored.
		 *
		 * @since 0.1.0
		 *
		 * @param bool $muted True during render requests.
		 */
		return (bool) apply_filters( 'glaciate_mute_changes', null !== Recorder::active() );
	}

	/**
	 * Captures a post's state before it changes.
	 *
	 * @param int $post_id Post ID.
	 * @return void
	 */
	public function before_post( $post_id ): void {
		$post_id = (int) $post_id;
		if ( $this->muted() ) {
			return;
		}
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post || in_array( $post->post_type, self::IGNORED_POST_TYPES, true ) ) {
			return;
		}
		// A post changed more than once before the flush keeps every state it passed through. Deletion has no
		// post_updated to hand over the state it ends: without this, a draft published and then deleted in one
		// request would look like a draft that was never public, and its addresses would never be checked again.
		$snapshot                = self::post_snapshot( $post );
		$this->posts[ $post_id ] = isset( $this->posts[ $post_id ] ) ? self::union( $this->posts[ $post_id ], $snapshot ) : $snapshot;
		$this->snapshot_descendants( $post_id );
		$this->schedule_flush();
	}

	/**
	 * Captures the current state of a post's descendants (child pages, attachments). Their permalinks contain the
	 * ancestor's slug, so moving or renaming the ancestor changes their addresses too.
	 *
	 * @param int $post_id Ancestor ID.
	 * @return void
	 */
	private function snapshot_descendants( int $post_id ): void {
		global $wpdb;
		$parents = array( $post_id );
		$seen    = array( $post_id => true );
		// Upper bound on descendants, so a huge tree can't stall a save.
		$budget = 5000;
		while ( $parents && $budget > 0 ) {
			$in = implode( ', ', array_fill( 0, count( $parents ), '%d' ) );
			// Walk through every status: a draft in the middle of a tree still lends its slug to published pages
			// below it. Posts that were never public are dropped when the changes are flushed.
			$sql = "SELECT ID FROM {$wpdb->posts} WHERE post_parent IN ($in) AND post_status <> 'auto-draft' AND post_type <> 'revision'";
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery -- $in holds placeholders only; the live tree must be read.
			$children = $wpdb->get_col( $wpdb->prepare( $sql, $parents ) );
			$parents  = array();
			foreach ( (array) $children as $child_id ) {
				$child_id = (int) $child_id;
				if ( isset( $seen[ $child_id ] ) ) {
					continue;
				}
				--$budget;
				$seen[ $child_id ] = true;
				$parents[]         = $child_id;
				$child             = get_post( $child_id );
				if ( $child instanceof \WP_Post && ! array_key_exists( $child_id, $this->posts ) ) {
					$this->posts[ $child_id ] = self::post_snapshot( $child );
				}
			}
		}//end while
	}

	/**
	 * Marks a post as changed without a "before" snapshot of its own (it may already have one).
	 *
	 * @param int $post_id Post ID.
	 * @return void
	 */
	public function touch_post( $post_id ): void {
		$post_id = (int) $post_id;
		if ( $this->muted() || $post_id <= 0 ) {
			return;
		}
		if ( ! array_key_exists( $post_id, $this->posts ) ) {
			$this->posts[ $post_id ] = null;
		}
		$this->schedule_flush();
	}

	/**
	 * Post updated: the old object gives a reliable "before" for fields (terms come from pre_post_update).
	 *
	 * @param int      $post_id Post ID.
	 * @param \WP_Post $after   New state.
	 * @param \WP_Post $before  Old state.
	 * @return void
	 */
	public function post_updated( $post_id, $after, $before ): void {
		if ( $this->muted() ) {
			return;
		}
		$post_id  = (int) $post_id;
		$snapshot = $before instanceof \WP_Post ? self::post_snapshot( $before, false ) : null;
		if ( null !== $snapshot ) {
			$this->posts[ $post_id ] = isset( $this->posts[ $post_id ] ) ? self::union( $this->posts[ $post_id ], $snapshot ) : $snapshot;
		}
		$this->touch_post( $post_id );
	}

	/**
	 * Status transitions, including scheduled posts going live (which bypass pre_post_update).
	 *
	 * @param string   $new_status New status.
	 * @param string   $old_status Old status.
	 * @param \WP_Post $post       Post.
	 * @return void
	 */
	public function post_transition( $new_status, $old_status, $post ): void {
		if ( $this->muted() || ! $post instanceof \WP_Post || in_array( $post->post_type, self::IGNORED_POST_TYPES, true ) ) {
			return;
		}
		if ( 'new' === $old_status ) {
			$this->created[ $post->ID ] = true;
		}
		if ( ! array_key_exists( $post->ID, $this->posts ) && 'new' !== $old_status ) {
			$snapshot                 = self::post_snapshot( $post );
			$snapshot['statuses']     = array( (string) $old_status );
			$this->posts[ $post->ID ] = $snapshot;
		}
		$this->touch_post( $post->ID );
	}

	/**
	 * Term assignments: the old term_taxonomy_ids belong to "before".
	 *
	 * @param int    $object_id  Object ID.
	 * @param array  $terms      Terms.
	 * @param array  $tt_ids     New term_taxonomy_ids.
	 * @param string $taxonomy   Taxonomy.
	 * @param bool   $append     Append mode.
	 * @param array  $old_tt_ids Previous term_taxonomy_ids.
	 * @return void
	 */
	public function object_terms( $object_id, $terms, $tt_ids, $taxonomy, $append, $old_tt_ids ): void {
		if ( $this->muted() ) {
			return;
		}
		$object_id = (int) $object_id;
		$post      = get_post( $object_id );
		if ( ! $post instanceof \WP_Post || in_array( $post->post_type, self::IGNORED_POST_TYPES, true ) ) {
			return;
		}
		$extra = array( 'tt' => array_map( 'intval', array_merge( (array) $old_tt_ids, (array) $tt_ids ) ) );
		// "before" now holds both sets, so it can't show the move: note it here.
		$old = array_map( 'intval', (array) $old_tt_ids );
		$new = array_map( 'intval', (array) $tt_ids );
		sort( $old );
		sort( $new );
		if ( $old !== $new ) {
			$this->moved[ $object_id ]['tt'] = true;
		}
		$this->posts[ $object_id ] = isset( $this->posts[ $object_id ] ) ? self::union( $this->posts[ $object_id ], $extra ) : self::union( self::post_snapshot( $post ), $extra );
		// The terms themselves don't change: their archives match the post's queries through "tt", and a term count
		// that moves is caught by term_taxonomy(). Noting them here would rebuild every page that links them.
		$this->touch_post( $object_id );
	}

	/**
	 * Post meta writes.
	 *
	 * @param int    $meta_id   Meta ID.
	 * @param int    $object_id Post ID.
	 * @param string $meta_key  Meta key.
	 * @return void
	 */
	public function post_meta( $meta_id, $object_id, $meta_key ): void {
		/**
		 * Filters post meta keys whose changes never affect the public site.
		 *
		 * @since 0.1.0
		 *
		 * @param string[] $keys Meta keys.
		 */
		$ignored = (array) apply_filters( 'glaciate_ignored_post_meta', array( '_edit_lock', '_edit_last', '_encloseme', '_pingme', '_wp_old_date', '_wp_trash_meta_status', '_wp_trash_meta_time', '_wp_desired_post_slug', '_wp_suggested_privacy_policy_content' ) );
		if ( in_array( (string) $meta_key, $ignored, true ) ) {
			return;
		}
		$this->before_post( (int) $object_id );
		if ( ! $this->muted() ) {
			// Queries can select by meta through filters the signature doesn't see.
			$this->moved[ (int) $object_id ]['meta'] = true;
		}
		$this->touch_post( (int) $object_id );
	}

	/**
	 * A comment was added or edited (wp_insert_comment, edit_comment). Only an approved comment is on the public
	 * site: one held for moderation, marked as spam or in the trash changes nothing a visitor sees, so it must not
	 * start a build. An edit that also changes the status is caught by comment_transition(), which WordPress fires
	 * after edit_comment with the old status, so an approved comment that an edit unapproves is still recorded.
	 *
	 * @param int $comment_id Comment ID.
	 * @return void
	 */
	public function comment( $comment_id ): void {
		if ( $this->muted() ) {
			return;
		}
		$comment = get_comment( (int) $comment_id );
		if ( $comment instanceof \WP_Comment && self::is_approved( $comment->comment_approved ) ) {
			$this->note_comment( $comment );
		}
	}

	/**
	 * Comment status changes (transition_comment_status): approval, unapproval, spam, trash, their reverses, and
	 * deletion ("delete"). Recorded when the comment is approved now or was approved before, i.e. when it appears on
	 * or leaves the public site.
	 *
	 * @param string      $new_status New status, as WordPress normalizes it ("approved", "unapproved", "spam", ...).
	 * @param string      $old_status Old status.
	 * @param \WP_Comment $comment    Comment (for a deletion, as it was before).
	 * @return void
	 */
	public function comment_transition( $new_status, $old_status, $comment ): void {
		if ( $this->muted() || ! $comment instanceof \WP_Comment ) {
			return;
		}
		if ( self::is_approved( $new_status ) || self::is_approved( $old_status ) ) {
			$this->note_comment( $comment );
		}
	}

	/**
	 * A post's approved comment count was recalculated (wp_update_comment_count). WordPress recounts on every status
	 * change and comment edit, whatever the comment's status; only a count that moved changes the post.
	 *
	 * @param int $post_id   Post ID.
	 * @param int $new_count New count.
	 * @param int $old_count Previous count.
	 * @return void
	 */
	public function comment_count( $post_id, $new_count = 0, $old_count = 0 ): void {
		if ( (int) $new_count !== (int) $old_count ) {
			$this->touch_post( (int) $post_id );
		}
	}

	/**
	 * Records a visible comment change and touches the comment's post.
	 *
	 * @param \WP_Comment $comment Comment.
	 * @return void
	 */
	private function note_comment( \WP_Comment $comment ): void {
		$this->other['comment'][ (string) (int) $comment->comment_ID ] = true;
		$this->touch_post( (int) $comment->comment_post_ID );
		$this->schedule_flush();
	}

	/**
	 * Whether a comment status means "shown to visitors": the stored value ("1") or a name WordPress uses for it.
	 *
	 * @param mixed $status Status.
	 * @return bool
	 */
	private static function is_approved( $status ): bool {
		return in_array( (string) $status, array( '1', 'approve', 'approved' ), true );
	}

	/**
	 * Captures a term's link before it changes.
	 *
	 * @param int    $term_id  Term ID.
	 * @param string $taxonomy Taxonomy.
	 * @return void
	 */
	public function before_term( $term_id, $taxonomy ): void {
		$this->note_term( (int) $term_id, (string) $taxonomy );
		// Child term archives contain the parent's slug in their address.
		if ( is_taxonomy_hierarchical( (string) $taxonomy ) ) {
			$children = get_term_children( (int) $term_id, (string) $taxonomy );
			foreach ( is_array( $children ) ? $children : array() as $child_id ) {
				$this->note_term( (int) $child_id, (string) $taxonomy );
			}
		}
	}

	/**
	 * Term created, edited or deleted.
	 *
	 * @param int    $term_id  Term ID.
	 * @param int    $tt_id    Term taxonomy ID.
	 * @param string $taxonomy Taxonomy.
	 * @return void
	 */
	public function term( $term_id, $tt_id, $taxonomy ): void {
		$this->note_term( (int) $term_id, (string) $taxonomy );
	}

	/**
	 * Captures a term's count before WordPress updates it (edit_term_taxonomy).
	 *
	 * @param int $tt_id Term taxonomy ID.
	 * @return void
	 */
	public function before_term_taxonomy( $tt_id ): void {
		global $wpdb;
		$tt_id = (int) $tt_id;
		if ( $this->muted() || array_key_exists( $tt_id, $this->counts ) ) {
			return;
		}
		$this->counts[ $tt_id ] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT count FROM {$wpdb->term_taxonomy} WHERE term_taxonomy_id = %d", $tt_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The count as stored, before core changes it; no API reads past the term cache.
	}

	/**
	 * Term counts (edited_term_taxonomy). Every post save recounts the post's terms; only a count that moved matters,
	 * and only to term lists, which may show counts or hide empty terms. Other term edits fire edited_term.
	 *
	 * @param int    $tt_id    Term taxonomy ID.
	 * @param string $taxonomy Taxonomy.
	 * @return void
	 */
	public function term_taxonomy( $tt_id, $taxonomy ): void {
		global $wpdb;
		$tt_id = (int) $tt_id;
		if ( $this->muted() || ! is_string( $taxonomy ) ) {
			return;
		}
		$count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT count FROM {$wpdb->term_taxonomy} WHERE term_taxonomy_id = %d", $tt_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- See before_term_taxonomy().
		if ( array_key_exists( $tt_id, $this->counts ) && $this->counts[ $tt_id ] === $count ) {
			return;
		}
		$this->counts[ $tt_id ]                 = $count;
		$this->other['term_count'][ $taxonomy ] = true;
		$this->schedule_flush();
	}

	/**
	 * Term meta writes.
	 *
	 * @param int $meta_id   Meta ID.
	 * @param int $object_id Term ID.
	 * @return void
	 */
	public function term_meta( $meta_id, $object_id ): void {
		$term = get_term( (int) $object_id );
		if ( $term instanceof \WP_Term ) {
			$this->note_term( (int) $term->term_id, (string) $term->taxonomy );
		}
	}

	/**
	 * Remembers a term and its current link.
	 *
	 * @param int    $term_id  Term ID.
	 * @param string $taxonomy Taxonomy.
	 * @return void
	 */
	private function note_term( int $term_id, string $taxonomy ): void {
		if ( $this->muted() || $term_id <= 0 ) {
			return;
		}
		if ( ! isset( $this->terms[ $term_id ] ) ) {
			$this->terms[ $term_id ] = array(
				'taxonomy' => $taxonomy,
				'urls'     => array(),
			);
		}
		$link = get_term_link( $term_id, $taxonomy );
		if ( is_string( $link ) ) {
			$this->terms[ $term_id ]['urls'][] = $link;
		}
		$this->schedule_flush();
	}

	/**
	 * User profile updated; the old nicename gives the old author archive URL.
	 *
	 * @param int      $user_id  User ID.
	 * @param \WP_User $old_data Old user object.
	 * @return void
	 */
	public function user_updated( $user_id, $old_data = null ): void {
		$this->touch_user( (int) $user_id );
		if ( $old_data instanceof \WP_User && ! $this->muted() ) {
			global $wp_rewrite;
			$link = $wp_rewrite->get_author_permastruct();
			if ( $link ) {
				$this->users[ (int) $user_id ][] = home_url( user_trailingslashit( str_replace( '%author%', $old_data->user_nicename, $link ) ) );
			}
		}
	}

	/**
	 * Marks a user as changed. Whether the user has published posts is noted now as well: delete_user fires while the
	 * posts still exist, and reassigning them afterwards fires no post hooks.
	 *
	 * @param int $user_id User ID.
	 * @return void
	 */
	public function touch_user( $user_id ): void {
		$user_id = (int) $user_id;
		if ( $this->muted() || $user_id <= 0 ) {
			return;
		}
		if ( ! isset( $this->users[ $user_id ] ) ) {
			$this->users[ $user_id ]          = array( get_author_posts_url( $user_id ) );
			$this->user_had_posts[ $user_id ] = Seeds::author_has_posts( $user_id );
		}
		$this->schedule_flush();
	}

	/**
	 * User meta writes (display-relevant keys only).
	 *
	 * @param int    $meta_id   Meta ID.
	 * @param int    $object_id User ID.
	 * @param string $meta_key  Meta key.
	 * @return void
	 */
	public function user_meta( $meta_id, $object_id, $meta_key ): void {
		/**
		 * Filters user meta keys whose changes rebuild that user's pages.
		 *
		 * @since 0.1.0
		 *
		 * @param string[] $keys Meta keys.
		 */
		$watched = (array) apply_filters( 'glaciate_watched_user_meta', array( 'first_name', 'last_name', 'nickname', 'description', 'display_name' ) );
		if ( in_array( (string) $meta_key, $watched, true ) ) {
			$this->touch_user( (int) $object_id );
		}
	}

	/**
	 * Option writes.
	 *
	 * @param string $name Option name.
	 * @return void
	 */
	public function option( $name ): void {
		$name = (string) $name;
		if ( $this->muted() || OptionRules::is_ignored( $name ) ) {
			return;
		}
		if ( OptionRules::is_global( $name ) ) {
			$this->other['full'][ 'option:' . $name ] = true;
		} else {
			$this->options[ $name ] = true;
		}
		$this->schedule_flush();
	}

	/**
	 * The plugin's settings were saved (update_option_glaciate_settings). WordPress fires this only when the stored
	 * value changed; a full build follows when the change can alter what is published or where.
	 *
	 * @param mixed $old_value Previous value.
	 * @param mixed $value     New value, as sanitized.
	 * @return void
	 */
	public function settings_updated( $old_value, $value ): void {
		$this->settings_changed( $old_value, $value );
	}

	/**
	 * The plugin's settings were stored for the first time (add_option_glaciate_settings). Until then every setting
	 * had its default value.
	 *
	 * @param string $option Option name.
	 * @param mixed  $value  Value, as sanitized.
	 * @return void
	 */
	public function settings_added( $option, $value ): void {
		$this->settings_changed( Settings::defaults(), $value );
	}

	/**
	 * Records a full change when a settings change can alter the published site.
	 *
	 * @param mixed $old_value Previous value.
	 * @param mixed $value     New value.
	 * @return void
	 */
	private function settings_changed( $old_value, $value ): void {
		if ( $this->muted() || ! OptionRules::settings_change_is_global( $old_value, $value ) ) {
			return;
		}
		$this->other['full'][ 'option:' . Settings::OPTION ] = true;
		$this->schedule_flush();
	}

	/**
	 * Code or theme changed: everything must be rebuilt.
	 *
	 * @return void
	 */
	public function full(): void {
		if ( $this->muted() ) {
			return;
		}
		$this->other['full']['code'] = true;
		$this->schedule_flush();
	}

	/**
	 * Registers the end-of-request flush once.
	 *
	 * @return void
	 */
	private function schedule_flush(): void {
		if ( ! $this->flush_registered ) {
			$this->flush_registered = true;
			add_action( 'shutdown', array( $this, 'flush' ), 5 );
		}
	}

	/**
	 * Writes the collected changes (also callable directly, e.g. from tests and WP-CLI).
	 *
	 * @return int Rows written.
	 */
	public function flush(): int {
		$repo    = new ChangeRepository();
		$written = 0;
		// User ID => has published posts, checked once per flush.
		$authors = array();

		foreach ( $this->posts as $post_id => $before ) {
			clean_post_cache( $post_id );
			$post  = get_post( $post_id );
			$after = $post instanceof \WP_Post ? self::post_snapshot( $post ) : null;
			if ( $post instanceof \WP_Post && in_array( $post->post_type, self::IGNORED_POST_TYPES, true ) ) {
				continue;
			}
			$snapshot = self::union( (array) $before, (array) $after );
			if ( ! $snapshot ) {
				continue;
			}
			if ( is_array( $before ) && null !== $after && empty( $this->created[ $post_id ] ) ) {
				$snapshot['moved'] = self::moved( $before, $after, array_keys( $this->moved[ $post_id ] ?? array() ) );
			}
			// A post that was never public and still isn't can't affect the static site.
			if ( ! array_intersect( $snapshot['statuses'] ?? array(), array( 'publish', 'inherit' ) ) ) {
				continue;
			}
			$snapshot['ids']  = array( $post_id );
			$snapshot['urls'] = array_values( array_unique( array_merge( $snapshot['urls'] ?? array(), self::author_archive_urls( $snapshot, $authors ) ) ) );
			$repo->record( 'post', (string) $post_id, $snapshot );
			++$written;
		}//end foreach

		$structure = (string) get_option( 'permalink_structure' );
		foreach ( $this->terms as $term_id => $info ) {
			$link = get_term_link( $term_id, $info['taxonomy'] );
			if ( is_string( $link ) ) {
				$info['urls'][] = $link;
			}
			$info['urls'] = array_values( array_unique( $info['urls'] ) );
			$repo->record( 'term', (string) $term_id, $info );
			++$written;
			if ( count( $info['urls'] ) > 1 && $this->term_change_moves_posts( $structure, (string) $info['taxonomy'], (int) $term_id ) ) {
				$repo->record( 'full', 'term-in-permalinks:' . $term_id );
			}
		}

		foreach ( $this->users as $user_id => $urls ) {
			$urls[] = get_author_posts_url( $user_id );
			$urls   = array_values( array_unique( $urls ) );
			// An author archive exists for the static site only while its user has published posts (D62). Without
			// any, before or after, the archive's addresses stay out of the change: WordPress answers them with an
			// empty page, which would publish the account's slug and name. Pages that show the user still depend
			// on the change through their recorded user dependencies.
			if ( empty( $this->user_had_posts[ $user_id ] ) && ! Seeds::author_has_posts( (int) $user_id ) ) {
				$urls = array();
			}
			$repo->record( 'user', (string) $user_id, array( 'urls' => $urls ) );
			++$written;
			if ( count( $urls ) > 1 && false !== strpos( $structure, '%author%' ) ) {
				// The author's slug is part of every post address.
				$repo->record( 'full', 'author-in-permalinks:' . $user_id );
			}
		}

		foreach ( array_keys( $this->options ) as $name ) {
			$repo->record( 'option', $name );
			++$written;
		}

		foreach ( $this->other as $type => $keys ) {
			foreach ( array_keys( $keys ) as $key ) {
				$repo->record( $type, (string) $key );
				++$written;
			}
		}

		$this->posts          = array();
		$this->terms          = array();
		$this->users          = array();
		$this->user_had_posts = array();
		$this->options        = array();
		$this->other          = array();
		$this->counts         = array();
		$this->moved          = array();
		$this->created        = array();

		if ( $written > 0 ) {
			/**
			 * Fires after content changes were recorded for the next incremental build.
			 *
			 * @since 0.1.0
			 *
			 * @param int $written Number of change rows written.
			 */
			do_action( 'glaciate_changes_recorded', $written );
		}
		return $written;
	}

	/**
	 * Author archives a post change can bring back or into existence: those of the post's authors who have published
	 * posts now, when the post is new or its author, status or type moved. A published archive is reached through its
	 * recorded query anyway, but an archive that was left out while its author had no posts has no dependencies left,
	 * and one never rendered has none yet; without this, only a link would lead an incremental build to it (D62).
	 *
	 * @param array<string,array<int,mixed>> $snapshot Post change snapshot.
	 * @param array<int,bool>                $authors  User ID => has published posts, filled in as users are checked.
	 * @return string[]
	 */
	private static function author_archive_urls( array $snapshot, array &$authors ): array {
		if ( ! in_array( Seeds::AUTHOR_POST_TYPE, (array) ( $snapshot['types'] ?? array() ), true ) ) {
			return array();
		}
		if ( isset( $snapshot['moved'] ) && ! array_intersect( array( 'authors', 'statuses', 'types' ), (array) $snapshot['moved'] ) ) {
			return array();
		}
		$urls = array();
		foreach ( array_unique( array_map( 'intval', (array) ( $snapshot['authors'] ?? array() ) ) ) as $author ) {
			if ( ! isset( $authors[ $author ] ) ) {
				$authors[ $author ] = Seeds::author_has_posts( $author );
			}
			if ( $authors[ $author ] ) {
				$urls[] = get_author_posts_url( $author );
			}
		}
		return $urls;
	}

	/**
	 * Does a term's address change also move posts? True when the permalink structure embeds the taxonomy.
	 *
	 * @param string $structure Permalink structure.
	 * @param string $taxonomy  Taxonomy.
	 * @param int    $term_id   Term ID.
	 * @return bool
	 */
	private function term_change_moves_posts( string $structure, string $taxonomy, int $term_id ): bool {
		$moves = ( 'category' === $taxonomy && false !== strpos( $structure, '%category%' ) )
			|| false !== strpos( $structure, '%' . $taxonomy . '%' );

		/**
		 * Filters whether a change to a term's address also changes post addresses (forcing a full build).
		 *
		 * Custom post types whose rewrite rules contain a taxonomy can return true here.
		 *
		 * @since 0.1.0
		 *
		 * @param bool   $moves    Default: the permalink structure contains the taxonomy tag.
		 * @param string $taxonomy Taxonomy.
		 * @param int    $term_id  Term ID.
		 */
		return (bool) apply_filters( 'glaciate_term_change_moves_posts', $moves, $taxonomy, $term_id );
	}

	/**
	 * Describes a post for query matching.
	 *
	 * @param \WP_Post $post       Post.
	 * @param bool     $with_terms Include current terms (false when the object may be stale).
	 * @return array<string,array<int,mixed>>
	 */
	public static function post_snapshot( \WP_Post $post, bool $with_terms = true ): array {
		$snapshot = array(
			'ids'       => array( (int) $post->ID ),
			'types'     => array( (string) $post->post_type ),
			'statuses'  => array( (string) $post->post_status ),
			'authors'   => array( (int) $post->post_author ),
			'parents'   => array( (int) $post->post_parent ),
			'names'     => array( (string) $post->post_name ),
			'dates'     => array( substr( (string) $post->post_date, 0, 10 ) ),
			'datetimes' => array( (string) $post->post_date ),
			'titles'    => array( (string) $post->post_title ),
			'orders'    => array( (int) $post->menu_order ),
			'modified'  => array( (string) $post->post_modified ),
			'protected' => array( '' === $post->post_password ? 0 : 1 ),
			'tt'        => array(),
			'urls'      => array(),
		);
		if ( $with_terms ) {
			$taxonomies = get_object_taxonomies( $post->post_type );
			if ( $taxonomies ) {
				$tt = wp_get_object_terms( $post->ID, $taxonomies, array( 'fields' => 'tt_ids' ) );
				if ( is_array( $tt ) ) {
					$snapshot['tt'] = array_map( 'intval', $tt );
				}
			}
		}
		if ( in_array( $post->post_status, array( 'publish', 'inherit' ), true ) && '' === $post->post_password ) {
			$link = get_permalink( $post );
			if ( $link ) {
				$snapshot['urls'][] = $link;
			}
		}
		return $snapshot;
	}

	/**
	 * The snapshot fields whose values differ between two states of a post.
	 *
	 * @param array<string,array<int,mixed>> $before Snapshot (possibly merged from several "before" states).
	 * @param array<string,array<int,mixed>> $after  Snapshot.
	 * @param string[]                       $known  Fields already known to have moved.
	 * @return string[]
	 */
	public static function moved( array $before, array $after, array $known = array() ): array {
		$moved = $known;
		// "meta" never shows in a snapshot: it is only ever known.
		foreach ( array_diff( array_merge( QuerySignature::FIELDS, array( 'titles', 'orders', 'modified' ) ), array( 'meta' ) ) as $field ) {
			if ( ! isset( $before[ $field ] ) ) {
				$moved[] = $field;
				continue;
			}
			$a = array_map( 'strval', (array) $before[ $field ] );
			$b = array_map( 'strval', (array) ( $after[ $field ] ?? array() ) );
			$a = array_values( array_unique( $a ) );
			$b = array_values( array_unique( $b ) );
			sort( $a );
			sort( $b );
			if ( $a !== $b ) {
				$moved[] = $field;
			}
		}
		$moved = array_values( array_unique( $moved ) );
		sort( $moved );
		return $moved;
	}

	/**
	 * Merges snapshots value-set by value-set.
	 *
	 * @param array<string,array<int,mixed>> $a Snapshot.
	 * @param array<string,array<int,mixed>> $b Snapshot.
	 * @return array<string,array<int,mixed>>
	 */
	public static function union( array $a, array $b ): array {
		foreach ( $b as $key => $values ) {
			$a[ $key ] = array_values( array_unique( array_merge( $a[ $key ] ?? array(), (array) $values ), SORT_REGULAR ) );
		}
		return $a;
	}
}
