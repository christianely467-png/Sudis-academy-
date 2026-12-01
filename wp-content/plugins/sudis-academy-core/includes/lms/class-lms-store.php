<?php
namespace Sudis\Academy\LMS;

defined( 'ABSPATH' ) || exit;

/** Enrollments, lesson progress and exam attempts (custom tables). */
final class Store {

	public static function t( string $name ): string {
		global $wpdb;
		return $wpdb->prefix . 'sudis_' . $name;
	}

	/** Called by Installer::create_table() through dbDelta. */
	public static function schema( string $charset ): array {
		$e = self::t( 'enrollments' );
		$p = self::t( 'progress' );
		$a = self::t( 'attempts' );
		return array(
			"CREATE TABLE {$e} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				user_id bigint(20) unsigned NOT NULL,
				course_id bigint(20) unsigned NOT NULL,
				status varchar(20) NOT NULL DEFAULT 'active',
				source varchar(20) NOT NULL DEFAULT 'free',
				enrolled_at datetime NOT NULL,
				completed_at datetime DEFAULT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY user_course (user_id,course_id),
				KEY course_id (course_id)
			) {$charset};",
			"CREATE TABLE {$p} (
				user_id bigint(20) unsigned NOT NULL,
				lesson_id bigint(20) unsigned NOT NULL,
				course_id bigint(20) unsigned NOT NULL,
				completed_at datetime NOT NULL,
				PRIMARY KEY  (user_id,lesson_id),
				KEY user_course (user_id,course_id)
			) {$charset};",
			"CREATE TABLE {$a} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				user_id bigint(20) unsigned NOT NULL,
				exam_id bigint(20) unsigned NOT NULL,
				course_id bigint(20) unsigned NOT NULL,
				score decimal(5,2) NOT NULL DEFAULT 0,
				correct smallint(5) unsigned NOT NULL DEFAULT 0,
				total smallint(5) unsigned NOT NULL DEFAULT 0,
				passed tinyint(1) NOT NULL DEFAULT 0,
				answers longtext NOT NULL,
				created_at datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY user_exam (user_id,exam_id)
			) {$charset};",
		);
	}

	private static function now(): string {
		return current_time( 'mysql', true );
	}

	/* Enrollments ------------------------------------------------------- */

	public static function enrollment( int $user_id, int $course_id ): ?object {
		global $wpdb;
		$t = self::t( 'enrollments' );
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE user_id = %d AND course_id = %d", $user_id, $course_id ) ) ?: null;
	}

	public static function is_enrolled( int $user_id, int $course_id ): bool {
		$e = self::enrollment( $user_id, $course_id );
		return $e && 'cancelled' !== $e->status;
	}

	public static function enroll( int $user_id, int $course_id, string $source ): bool {
		global $wpdb;
		$existing = self::enrollment( $user_id, $course_id );
		if ( $existing ) {
			if ( 'cancelled' === $existing->status ) {
				$wpdb->update( self::t( 'enrollments' ), array( 'status' => 'active', 'source' => $source, 'enrolled_at' => self::now() ), array( 'id' => $existing->id ) );
			}
			return true;
		}
		$ok = (bool) $wpdb->insert(
			self::t( 'enrollments' ),
			array( 'user_id' => $user_id, 'course_id' => $course_id, 'status' => 'active', 'source' => $source, 'enrolled_at' => self::now() )
		);
		if ( $ok ) {
			do_action( 'sudis_academy_enrolled', $user_id, $course_id, $source );
		}
		return $ok;
	}

	public static function cancel( int $user_id, int $course_id ): void {
		global $wpdb;
		$wpdb->update( self::t( 'enrollments' ), array( 'status' => 'cancelled' ), array( 'user_id' => $user_id, 'course_id' => $course_id ) );
	}

	public static function mark_course_completed( int $user_id, int $course_id ): bool {
		global $wpdb;
		$e = self::enrollment( $user_id, $course_id );
		if ( ! $e || 'completed' === $e->status ) {
			return false;
		}
		$wpdb->update( self::t( 'enrollments' ), array( 'status' => 'completed', 'completed_at' => self::now() ), array( 'id' => $e->id ) );
		return true;
	}

	/** @return object[] enrollments of a user, newest first */
	public static function user_enrollments( int $user_id ): array {
		global $wpdb;
		$t = self::t( 'enrollments' );
		return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE user_id = %d AND status <> 'cancelled' ORDER BY enrolled_at DESC", $user_id ) );
	}

	/** @return object[] */
	public static function all_enrollments( int $course_id = 0, int $limit = 200 ): array {
		global $wpdb;
		$t = self::t( 'enrollments' );
		if ( $course_id ) {
			return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE course_id = %d ORDER BY enrolled_at DESC LIMIT %d", $course_id, $limit ) );
		}
		return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} ORDER BY enrolled_at DESC LIMIT %d", $limit ) );
	}

	/* Lesson progress --------------------------------------------------- */

	public static function complete_lesson( int $user_id, int $lesson_id, int $course_id ): void {
		global $wpdb;
		if ( self::lesson_done( $user_id, $lesson_id ) ) {
			return;
		}
		$wpdb->insert( self::t( 'progress' ), array( 'user_id' => $user_id, 'lesson_id' => $lesson_id, 'course_id' => $course_id, 'completed_at' => self::now() ) );
	}

	public static function lesson_done( int $user_id, int $lesson_id ): bool {
		global $wpdb;
		$t = self::t( 'progress' );
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$t} WHERE user_id = %d AND lesson_id = %d", $user_id, $lesson_id ) );
	}

	/** @return int[] completed lesson IDs for a course */
	public static function done_lessons( int $user_id, int $course_id ): array {
		global $wpdb;
		$t = self::t( 'progress' );
		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT lesson_id FROM {$t} WHERE user_id = %d AND course_id = %d", $user_id, $course_id ) ) );
	}

	/* Exam attempts ----------------------------------------------------- */

	public static function add_attempt( int $user_id, int $exam_id, int $course_id, float $score, int $correct, int $total, bool $passed, array $answers ): int {
		global $wpdb;
		$wpdb->insert(
			self::t( 'attempts' ),
			array(
				'user_id'    => $user_id,
				'exam_id'    => $exam_id,
				'course_id'  => $course_id,
				'score'      => $score,
				'correct'    => $correct,
				'total'      => $total,
				'passed'     => $passed ? 1 : 0,
				'answers'    => wp_json_encode( $answers ),
				'created_at' => self::now(),
			)
		);
		return (int) $wpdb->insert_id;
	}

	public static function attempt( int $id ): ?object {
		global $wpdb;
		$t = self::t( 'attempts' );
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE id = %d", $id ) ) ?: null;
	}

	public static function attempt_count( int $user_id, int $exam_id ): int {
		global $wpdb;
		$t = self::t( 'attempts' );
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t} WHERE user_id = %d AND exam_id = %d", $user_id, $exam_id ) );
	}

	public static function best_score( int $user_id, int $exam_id ): ?float {
		global $wpdb;
		$t   = self::t( 'attempts' );
		$val = $wpdb->get_var( $wpdb->prepare( "SELECT MAX(score) FROM {$t} WHERE user_id = %d AND exam_id = %d", $user_id, $exam_id ) );
		return null === $val ? null : (float) $val;
	}

	public static function has_passed( int $user_id, int $exam_id ): bool {
		global $wpdb;
		$t = self::t( 'attempts' );
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$t} WHERE user_id = %d AND exam_id = %d AND passed = 1 LIMIT 1", $user_id, $exam_id ) );
	}
}
