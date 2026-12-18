<?php
/**
 * The one way a restore asks its questions.
 *
 * @package WPCheckpoint
 */

namespace WPCheckpoint\Jobs;

use WPCheckpoint\Files\NotHeldKinds;
use WPCheckpoint\Restore\LinkedTargets;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- job errors; the presenter cleans them.

/**
 * A restore nobody attends (RestoreJob::options()'s "unattended") is never
 * answered, so a question would leave it paused until the engine gives it
 * up days later, without a reason anybody reads. Every question of the
 * restore's steps therefore goes through ask(), and every kind of question
 * is registered in KINDS as one of:
 *
 * - POLICY: the options carry a policy for it, which an unattended restore
 *   must give before it starts (RestoreJob::options() refuses it otherwise),
 *   so the step does not come to ask. Should it (a policy that is not
 *   there), the restore fails here and names the policy.
 * - FAILS: there is no policy, and nothing answers in a person's place: an
 *   unattended restore fails, with what it would have asked.
 * - ASKS: asked of an unattended restore too; the entry says why.
 *
 * A kind that is not registered is refused (a programming error), attended
 * or not. RestoreAskUsageTest holds the steps to this: StepResult::ask() is
 * called here and nowhere else in a restore.
 */
final class RestoreAsk {

	const POLICY = 'policy';
	const FAILS  = 'fails';
	const ASKS   = 'asks';

	/**
	 * Kind of question => how an unattended restore meets it, and the policy's key (POLICY), what the question is
	 * about (FAILS), or why it is asked all the same (ASKS).
	 */
	const KINDS = array(
		'tables_of_either_installation'           => array( self::POLICY, 'uncertain_tables' ),
		'tables_shared_with_another_installation' => array( self::POLICY, 'shared_tables' ),
		LinkedTargets::KIND                       => array( self::POLICY, LinkedTargets::POLICY_KEY ),
		SwapStep::UNVERIFIED_KIND                 => array( self::POLICY, RestoreJob::UNVERIFIED ),
		'free_space_unknown'                      => array( self::FAILS, 'whether to go on although this server does not say how much free space there is for the files the restore stages (nothing of the site was changed)' ),
		RestoreFilesPreflightStep::UNMAPPED_KIND  => array( self::FAILS, 'whether to go on without the paths of the backup that belong to none of this site\'s content directories (nothing of the site was changed)' ),
		RestoreFilesPreflightStep::EMPTY_KIND     => array( self::FAILS, 'whether to keep or replace the content directories the backup lists no file for while this site\'s hold files (nothing of the site was changed)' ),
		RestoreFilesPreflightStep::MISSING_KIND   => array( self::FAILS, 'whether to go on although files and directories would or may be missing after the restore (this site has them, or the backup counts them without a name they can be found by on this site): the backup does not hold them (they could not be read when it was made, were left out of it, or are of a kind a backup does not hold), and the restore replaces the content directories they are in (nothing of the site was changed). The restore option "' . RestoreJob::ACCEPT_NOT_HELD . '" lets a restore nobody attends go on only where all of them are of a kind a backup does not hold (' . NotHeldKinds::ENGLISH . '); it does not cover paths that could not be read or were left out' ),
		SwapStep::UNVERIFIED_UNREAD_KIND          => array( self::POLICY, RestoreJob::UNVERIFIED ),
		SwapStep::CARRY_UNREAD_KIND               => array( self::ASKS, 'The question of a carry that failed, of an undo or of a put-back, asked again after the answer to put the site back could not be acted on; as that question: a person started the undo or the put-back, and the site is open as it is while it waits. Not answered by the end of the time the restore can be undone in, an undo\'s is answered "keep" (JobRepository::reap()): the undo is given up and the restored site stays. A put-back\'s has no deadline: nothing answers it but a person (reap() leaves it).' ),
		SwapStep::CARRY_KIND                      => array( self::ASKS, 'Asked by an undo, which a person starts for a restore that has completed; the site is open as it is while it waits, and failing here would end the undo halfway. Not answered by the end of the time the restore can be undone in, it is answered "keep" (JobRepository::reap()): the undo is given up and the restored site stays.' ),
		SwapStep::REDO_CARRY_KIND                 => array( self::ASKS, 'Asked by a redo, which a person starts after an undo; the site is open as the undo left it while it waits. Not answered by the end of the time a redo can be made in, the job ends undone and the site stays as the undo left it (JobRepository::reap()).' ),
		SwapStep::AFTER_UNDO_KIND                 => array( self::ASKS, 'Asked at the end of an undo, which a person starts; the site the undo put back is open while it waits, and either answer is a decision about a site already changed. Not answered by the end of the time a redo can be made in, the job ends undone and the site stays as the undo put it back (JobRepository::reap()).' ),
	);

	/**
	 * Ask: the step's result, or the failure of a restore nobody attends.
	 *
	 * @param JobContext                       $context   Context.
	 * @param array<string, mixed>             $cursor    Cursor to keep.
	 * @param array<int, array<string, mixed>> $questions Questions (JobRepository::validate_questions()), each with a registered kind.
	 * @param string                           $message   Progress text.
	 * @return StepResult
	 * @throws \LogicException When a question's kind is not registered.
	 * @throws Stopped When the restore is unattended and a question is not one asked of it.
	 */
	public static function ask( JobContext $context, array $cursor, array $questions, string $message ): StepResult {
		$unattended = true === ( $context->options()['unattended'] ?? false );
		$refused    = array();
		$ids        = array();
		foreach ( $questions as $question ) {
			$kind = (string) ( $question['kind'] ?? '' );
			if ( ! isset( self::KINDS[ $kind ] ) ) {
				throw new \LogicException( sprintf( 'The restore asks a question of a kind that is not registered (%s): register it in RestoreAsk::KINDS.', $kind ) );
			}
			if ( ! $unattended || self::ASKS === self::KINDS[ $kind ][0] ) {
				continue;
			}
			$ids[]     = (string) ( $question['id'] ?? '' );
			$refused[] = self::refusal( $kind, self::KINDS[ $kind ][0], self::KINDS[ $kind ][1] );
		}
		if ( array() !== $refused ) {
			throw new Stopped( sprintf( 'This restore runs unattended, and it came to a decision only a person can make: %s. Nothing answers such a question in a person\'s place, so the restore stopped. Start the restore attended to decide it.', implode( '; ', $refused ) ), $ids );
		}
		return StepResult::ask( $cursor, $questions, $message );
	}

	/**
	 * What an unattended restore is told it would have been asked.
	 *
	 * @param string $kind  The question's kind.
	 * @param string $mode  POLICY or FAILS.
	 * @param string $about The policy's key (POLICY), or what the question is about (FAILS).
	 * @return string
	 */
	private static function refusal( string $kind, string $mode, string $about ): string {
		if ( self::POLICY !== $mode ) {
			return $about;
		}
		return sprintf( '%1$s (set the restore policy "%2$s")', RestoreJob::POLICY_SUBJECTS[ $about ] ?? $kind, $about );
	}
}
