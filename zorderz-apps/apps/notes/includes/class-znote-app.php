<?php
/**
 * ZNOTE_App - the Notes card on the home screen: "Note", "My notes" and today's reminders.
 *
 * The platform draws the card's frame; this draws a skeleton with no data in it, and the page script (assets/js/notes.js)
 * fills Today once the home screen is up. Opened on its own it is the same card. Required only inside after_setup_theme.
 *
 * @package Zorderz\Notes
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZNOTE_App implements \Zorderz\Widget_App_Interface {

	public function get_config(): array {
		return array(
			'id'          => ZNOTE_APP_ID,
			'nm'          => __( 'Notes', 'zorderz' ),
			'icon'        => 'sticky-note',
			'cat'         => 'team',
			'cc'          => '#56B4E9',   // the Team group's colour; the group decides what is drawn
			'desc'        => __( 'Notes and reminders kept with the job they are about.', 'zorderz' ),
			'roles'       => array( 'administrator', 'zdz_owner', 'zdz_admin', 'zdz_sales', 'zdz_operator', 'zdz_mfg', 'zdz_tech' ),   // never the shared device
			'bridge_type' => 'inline_widget',
			'admin_url'   => admin_url( 'admin.php?page=zdz-core-settings' ),
			'classes'     => array( 'ZNOTE_App', 'ZNOTE_Notes', 'ZNOTE_Today', 'ZNOTE_Remind', 'ZNOTE_Ajax', 'ZNOTE_DB' ),
		);
	}

	public function render_mobile_view( int $user_id ): void {
		echo (string) $this->render_dashboard_widget( $user_id ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built below from escaped words and fixed markup
	}

	public function render_dashboard_widget( int $user_id ): ?string {
		if ( ! ZNOTE_Notes::may_use( $user_id ) ) {
			return null;
		}
		$html = '<div class="znote-w" data-zdz-ask="off">'
			. '<div class="znote-w-bar">'
			. '<button type="button" class="zdz-btn zdz-btn--primary znote-new" data-znote="new">' . esc_html( ZNOTE_Alone::on() ? __( 'New note', 'zorderz' ) : __( 'Note', 'zorderz' ) ) . '</button>'
			. '<button type="button" class="zdz-btn zdz-btn--quiet znote-mine" data-znote="mine">' . esc_html__( 'My notes', 'zorderz' ) . '</button>'
			. '</div>'
			. '<div class="znote-today" aria-live="polite"></div>'
			. '<noscript>' . esc_html__( 'Notes needs JavaScript.', 'zorderz' ) . '</noscript>'
			. '</div>';
		// The page script may still be on its way when this runs: ask again for a few seconds, and once more when every
		// card has been drawn.
		return $html . "<script>(function(){var n=0;function boot(){var N=window.ZDZNotes;if(N&&N.mountWidget){Array.prototype.forEach.call(document.querySelectorAll('.znote-w'),N.mountWidget);}"
			. "else if(++n<150){setTimeout(boot,60);}}boot();document.addEventListener('zdz_widgets_rendered',boot,{once:true});})();</script>";
	}

	/** @return array<string,string> what reads differently where nobody else is there */
	private static function words_alone(): array {
		return array(
			'note'        => __( 'New note', 'zorderz' ),
			'keptWith'    => __( 'It is kept with %s.', 'zorderz' ),
			'keptWithMkt' => __( 'It is kept with this sign, trailer or walk.', 'zorderz' ),
			'keptWithJob' => __( 'It is kept with this job.', 'zorderz' ),
			'findsJob'    => __( 'Say a day in it ("call Pat on Tuesday"), and it comes back on that day.', 'zorderz' ),
			'noNotes'     => __( 'No notes yet. Press New note to write one.', 'zorderz' ),
			/* translators: %s: the day ("On Tue, Jan 5") */
			'shows'       => __( '%s. It stands on your home screen that day.', 'zorderz' ),
		);
	}

	/**
	 * Every word the page script shows, by key: the script holds none of its own. %s and %d stand for what is put in.
	 *
	 * @return array<string,string>
	 */
	public static function words(): array {
		return ( ZNOTE_Alone::on() ? self::words_alone() : array() ) + array(
			// the Note sheet
			'note'            => __( 'Note', 'zorderz' ),
			'yourNote'        => __( 'Your note', 'zorderz' ),
			'whatToRemember'  => __( 'What to remember', 'zorderz' ),
			'typeIt'          => __( 'Type it, or use the microphone on your keyboard.', 'zorderz' ),
			'keptWith'        => __( 'It is kept with %s. Only you see it until you choose otherwise.', 'zorderz' ),
			'keptWithMkt'     => __( 'It is kept with this sign, trailer or walk. Only you see it until you choose otherwise.', 'zorderz' ),
			'keptWithJob'     => __( 'It is kept with this job. Only you see it until you choose otherwise.', 'zorderz' ),
			'findsJob'        => __( 'The app keeps where you are and finds the job it is about. Only you see it until you choose otherwise.', 'zorderz' ),
			'onlyYou'         => __( 'Only you see it.', 'zorderz' ),
			'pvOnlyTests'     => __( 'Privacy View: notes can be written only on a Project marked as a test, or on no job.', 'zorderz' ),
			'pvNoJob'         => __( 'It is kept on no job. Only you see it.', 'zorderz' ),
			'theNote'         => __( 'The note', 'zorderz' ),
			'save'            => __( 'Save', 'zorderz' ),
			'saving'          => __( 'Saving…', 'zorderz' ),
			'saved'           => __( 'Saved.', 'zorderz' ),
			'cancel'          => __( 'Cancel', 'zorderz' ),
			'close'           => __( 'Close', 'zorderz' ),
			'done'            => __( 'Done', 'zorderz' ),
			'undo'            => __( 'Undo', 'zorderz' ),
			'edit'            => __( 'Edit', 'zorderz' ),
			'remove'          => __( 'Remove', 'zorderz' ),
			'removeAgain'     => __( 'Press again to remove', 'zorderz' ),
			'removed'         => __( 'Removed.', 'zorderz' ),
			'failed'          => __( 'That did not work. Try again.', 'zorderz' ),
			// who wrote it, when
			'from'            => __( 'From %s', 'zorderz' ),
			'edited'          => __( '%s (edited)', 'zorderz' ),
			'justYou'         => __( 'Just you', 'zorderz' ),
			'onTheJob'        => __( 'On the job', 'zorderz' ),
			// which job
			'job'             => __( 'Job', 'zorderz' ),
			'closedJob'       => __( 'On a job you cannot open now', 'zorderz' ),
			'whyOpened'       => __( 'you wrote it there', 'zorderz' ),
			'whyHere'         => __( 'where you were', 'zorderz' ),
			'whyPhotos'       => __( 'from your photos there', 'zorderz' ),
			'whyChosen'       => __( 'you chose it', 'zorderz' ),
			'whyNamed'        => __( 'you named it', 'zorderz' ),
			'notThisJob'      => __( 'Not this job', 'zorderz' ),
			'whichJob'        => __( 'Which job is it about?', 'zorderz' ),
			'noneOfThese'     => __( 'None of these', 'zorderz' ),
			'noJob'           => __( 'No job. Write it from a Project to keep it there.', 'zorderz' ),
			// the marketing it is kept with
			'marketing'       => __( 'Marketing', 'zorderz' ),
			'away'            => __( 'written %s from it', 'zorderz' ),
			'duringWalk'      => __( 'written during the walk', 'zorderz' ),
			'there'           => __( 'written there', 'zorderz' ),
			'notAboutThis'    => __( 'Not about this', 'zorderz' ),
			// who sees it
			'whoSees'         => __( 'Who sees it', 'zorderz' ),
			'everyoneJob'     => __( 'Everyone on the job', 'zorderz' ),
			'everyoneJobMkt'  => __( 'Everyone on the job and the %s', 'zorderz' ),
			'everyoneIt'      => __( 'Everyone on it', 'zorderz' ),
			'seesJob'         => __( 'Shown on the Project to whoever opens it. Nobody is sent a notice.', 'zorderz' ),
			'seesJobTold'     => __( 'Shown on the Project to whoever opens it.', 'zorderz' ),
			'tell'            => __( 'Tell the people on it', 'zorderz' ),
			'tellHint'        => __( 'They get a message from you with the start of the note.', 'zorderz' ),
			'tellWait'        => __( 'Tick it, then press "%s": they get a message from you with the start of the note.', 'zorderz' ),
			'told'            => __( 'They were last told on %s.', 'zorderz' ),
			// the CRM, from an opened job
			'crm'             => __( 'CRM', 'zorderz' ),
			'crmCopy'         => __( 'Copy to the CRM', 'zorderz' ),
			'crmHint'         => __( 'It is written on this job\'s own lead, for whoever reads it there. What you change here later is not changed there.', 'zorderz' ),
			'crmCopied'       => __( 'It was last copied on %s.', 'zorderz' ),
			'seesJobMkt'      => __( 'Shown on the Project to whoever opens it, and on its marketing card to whoever it belongs to and the owners. Nobody is sent a notice.', 'zorderz' ),
			'seesMkt'         => __( 'Shown on its marketing card to whoever it belongs to and the owners. Nobody is sent a notice.', 'zorderz' ),
			'seesYouJob'      => __( 'Only you see it, on the Project and in My notes.', 'zorderz' ),
			'seesYou'         => __( 'Only you see it, in My notes.', 'zorderz' ),
			// the reader's suggestion
			'crewAsk'         => __( 'Charts thinks everyone on the job should see this note.', 'zorderz' ),
			'crewYes'         => __( 'Share with the job', 'zorderz' ),
			'crewYesIt'       => __( 'Share with everyone on it', 'zorderz' ),
			'crewNo'          => __( 'Keep it to me', 'zorderz' ),
			'chartsSet'       => __( 'Charts set this from the note.', 'zorderz' ),
			'setByCharts'     => __( '%s · set by Charts', 'zorderz' ),
			// when it comes up
			'remind'          => __( 'Remind', 'zorderz' ),
			'whenNone'        => __( 'No reminder', 'zorderz' ),
			'whenDate'        => __( 'On a day', 'zorderz' ),
			'whenInstall'     => __( 'On the install day', 'zorderz' ),
			'whenVisit'       => __( 'Next time there', 'zorderz' ),
			'theDay'          => __( 'The day', 'zorderz' ),
			'setDay'          => __( 'Set the day', 'zorderz' ),
			'shows'           => __( '%s. It shows on your Today card.', 'zorderz' ),
			'showsJob'        => __( '%s. It shows on your Today card, and on the Today card of each person on the job.', 'zorderz' ),
			'showsMkt'        => __( '%s. It shows on your Today card, and on the Today card of whoever it belongs to.', 'zorderz' ),
			'showsJobMkt'     => __( '%s. It shows on your Today card, and on the Today card of each person on the job and of whoever it belongs to.', 'zorderz' ),
			'noFix'           => __( 'No location was kept with this note.', 'zorderz' ),
			'fixKept'         => __( 'Where you wrote it was kept with the note.', 'zorderz' ),
			// the home card and the lists
			'today'           => __( 'Today', 'zorderz' ),
			'yesterday'       => __( 'Yesterday', 'zorderz' ),
			'atThisJob'       => __( 'You are at this job', 'zorderz' ),
			'loadingToday'    => __( 'Today…', 'zorderz' ),
			'moreToday'       => __( '%d more for today.', 'zorderz' ),
			'todayNone'       => __( 'Nothing for today. A note with a day comes up here.', 'zorderz' ),
			'todayFailed'     => __( 'Today\'s reminders could not be read just now.', 'zorderz' ),
			'myNotes'         => __( 'My notes', 'zorderz' ),
			'loading'         => __( 'Loading…', 'zorderz' ),
			'showMore'        => __( 'Show more', 'zorderz' ),
			'noNotes'         => __( 'No notes yet. Press Note on your home screen to write one.', 'zorderz' ),
			'readFailed'      => __( 'Notes could not be read just now. Try again in a minute.', 'zorderz' ),
			// "Notes" on a Project and on a marketing card
			'notes'           => __( 'Notes', 'zorderz' ),
			'notesJob'        => __( 'Notes for this job', 'zorderz' ),
			'addNote'         => __( 'Add a note', 'zorderz' ),
			'older'           => __( '%d older notes are not shown.', 'zorderz' ),
			'jobFoot'         => __( 'Notes on the job show to whoever opens this Project.', 'zorderz' ),
			'jobEmpty'        => __( 'No notes yet. A note you add here is kept with this job.', 'zorderz' ),
			'mktFoot'         => __( 'Notes written here show to whoever it belongs to and the owners, when shared.', 'zorderz' ),
			'mktEmpty'        => __( 'No notes yet. A note written here, or added here, is kept with it.', 'zorderz' ),
			// a reminder from the ask bar
			'barMe'           => __( 'Set a reminder', 'zorderz' ),
			'barJob'          => __( 'Remind everyone on the job', 'zorderz' ),
			'barDesc'         => __( '“%s” · saved in Notes now; you can undo it', 'zorderz' ),
			'reminder'        => __( 'Reminder', 'zorderz' ),
			'reminderSet'     => __( 'Reminder set.', 'zorderz' ),
			'savedToNotes'    => __( 'Saved to your notes.', 'zorderz' ),
			'undone'          => __( 'Undone. The reminder is removed.', 'zorderz' ),
			'whichJobMe'      => __( 'Which job is it for?', 'zorderz' ),
			'whichJobAll'     => __( 'Which job is it for? Everyone on that job will see it.', 'zorderz' ),
			'noJobs'          => __( 'No job of yours to choose from. Open the Project and add the note there, or say the customer’s name or street.', 'zorderz' ),
			'test'            => __( '%s · Test', 'zorderz' ),
			'nothingYet'      => __( 'Nothing is saved until you choose.', 'zorderz' ),
		);
	}
}
