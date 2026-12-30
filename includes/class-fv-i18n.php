<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * English / French for everything voters see (voting page, emails, results, PDF declarations).
 * Independent of the site's WordPress language so voters can switch with one click.
 */
class FV_I18n {

	const COOKIE = 'fv_lang';

	private static $lang = null;

	public static function langs() {
		return array( 'en' => 'English', 'fr' => 'Français' );
	}

	/** Current voter language: ?fv_lang= > cookie > browser preference > English. */
	public static function lang() {
		if ( null !== self::$lang ) {
			return self::$lang;
		}
		$l = '';
		if ( isset( $_GET['fv_lang'] ) ) {
			$l = sanitize_key( $_GET['fv_lang'] );
		} elseif ( isset( $_GET['lang'] ) && in_array( $_GET['lang'], array( 'en', 'fr' ), true ) ) { // the website's English / Français switch
			$l = sanitize_key( $_GET['lang'] );
		} elseif ( isset( $_COOKIE['btm_lang'] ) && in_array( $_COOKIE['btm_lang'], array( 'en', 'fr' ), true ) ) { // the website's language, set by any Boxing Canada app
			$l = sanitize_key( $_COOKIE['btm_lang'] );
		} elseif ( isset( $_COOKIE[ self::COOKIE ] ) ) {
			$l = sanitize_key( $_COOKIE[ self::COOKIE ] );
		} elseif ( ! empty( $_SERVER['HTTP_ACCEPT_LANGUAGE'] ) && 0 === stripos( sanitize_text_field( wp_unslash( $_SERVER['HTTP_ACCEPT_LANGUAGE'] ) ), 'fr' ) ) {
			$l = 'fr';
		}
		self::$lang = ( 'fr' === $l ) ? 'fr' : 'en';
		return self::$lang;
	}

	public static function set( $lang ) {
		self::$lang = ( 'fr' === $lang ) ? 'fr' : 'en';
	}

	/** Remember an explicit choice from the toggle. */
	public static function persist_choice() {
		static $done = false;
		if ( ! $done && isset( $_GET['fv_lang'] ) && ! headers_sent() ) {
			$done = true;
			setcookie( self::COOKIE, self::lang(), array(
				'expires'  => time() + YEAR_IN_SECONDS,
				'path'     => COOKIEPATH ? COOKIEPATH : '/',
				'secure'   => is_ssl(),
				'httponly' => true,
				'samesite' => 'Lax',
			) );
		}
	}

	/**
	 * The management screens are written in English with __(): their French is in fr-screens.php. Used when the person
	 * reads the website in French (or, in the WordPress dashboard, when their WordPress profile is in French).
	 */
	public static function init_screens() {
		add_filter( 'gettext_formal-voting', function ( $translation, $text ) {
			return self::screens_in_french() ? self::french_screen( $text, $translation ) : $translation;
		}, 10, 2 );
		add_filter( 'ngettext_formal-voting', function ( $translation, $single, $plural, $number ) {
			return self::screens_in_french() ? self::french_screen( abs( $number ) < 2 ? $single : $plural, $translation ) : $translation;
		}, 10, 4 );
	}

	/** Set while a PDF record is built: it is written in English. */
	public static $english_record = false;

	public static function screens_in_french() {
		if ( self::$english_record ) {
			return false;
		}
		static $dash = null;
		if ( null === $dash ) { // a WordPress dashboard screen, or a form sent from one (the website's forms go through wp-admin too)
			$dash = is_admin() && ( ! ( wp_doing_ajax() || 'admin-post.php' === basename( (string) ( $_SERVER['SCRIPT_NAME'] ?? '' ) ) ) || false !== strpos( (string) wp_get_raw_referer(), '/wp-admin/' ) );
		}
		return $dash ? ( function_exists( 'wp_get_current_user' ) && 0 === strpos( get_user_locale(), 'fr' ) ) : 'fr' === self::lang();
	}

	/** Language of the management screens ('en' or 'fr'). */
	public static function screen_lang() {
		return self::screens_in_french() ? 'fr' : 'en';
	}

	private static function french_screen( $text, $default ) {
		static $all = null;
		if ( null === $all ) {
			$all = require FV_DIR . 'includes/fr-screens.php';
		}
		return isset( $all[ $text ] ) ? $all[ $text ] : $default;
	}

	/** Translate a key; extra args are sprintf'd in. */
	public static function t( $key, ...$args ) {
		return self::in( self::lang(), $key, ...$args );
	}

	public static function in( $lang, $key, ...$args ) {
		$s = self::strings();
		$str = isset( $s[ $key ][ $lang ] ) ? $s[ $key ][ $lang ] : ( isset( $s[ $key ]['en'] ) ? $s[ $key ]['en'] : $key );
		return $args ? vsprintf( $str, $args ) : $str;
	}

	/** Pick the French value when French is active and filled in, else English. */
	public static function pick( $en, $fr, $lang = null ) {
		$lang = $lang ? $lang : self::lang();
		return ( 'fr' === $lang && '' !== trim( (string) $fr ) ) ? $fr : $en;
	}

	/** The organisation's name on documents (minutes, vote records): "Boxing Canada" / "Boxe Canada". */
	public static function org( $lang = null ) {
		$lang = $lang ? $lang : self::lang();
		return (string) apply_filters( 'fv_org_name', 'fr' === $lang ? 'Boxe Canada' : 'Boxing Canada', $lang );
	}

	public static function meeting_title( $m, $lang = null ) {
		return self::pick( $m->title, isset( $m->title_fr ) ? $m->title_fr : '', $lang );
	}

	public static function ballot_title( $b, $lang = null ) {
		return self::pick( $b->title, isset( $b->title_fr ) ? $b->title_fr : '', $lang );
	}

	public static function ballot_desc( $b, $lang = null ) {
		return self::pick( (string) $b->description, isset( $b->description_fr ) ? (string) $b->description_fr : '', $lang );
	}

	/** Label of option $i in the given language. Motions use built-in bilingual labels. */
	public static function option( $b, $i, $lang = null ) {
		$lang = $lang ? $lang : self::lang();
		if ( FV_Items::is_motion_vote( $b ) ) {
			$keys = array( 'opt_for', 'opt_against', 'opt_abstain' );
			return isset( $keys[ $i ] ) ? self::in( $lang, $keys[ $i ] ) : '#' . $i;
		}
		$en = isset( $b->options[ $i ] ) ? $b->options[ $i ] : '#' . $i;
		$fr = isset( $b->options_fr[ $i ] ) ? $b->options_fr[ $i ] : '';
		return self::pick( $en, $fr, $lang );
	}

	public static function branch_name( $p, $lang = null ) {
		$lang = $lang ? $lang : self::lang();
		if ( 'fr' === $lang ) {
			$fr = self::province_fr();
			$defaults = FV_DB::default_provinces();
			// Use the French name only when the admin kept the standard English name.
			if ( isset( $fr[ $p->code ], $defaults[ $p->code ] ) && $defaults[ $p->code ] === $p->name ) {
				return $fr[ $p->code ];
			}
		}
		return $p->name;
	}

	public static function province_fr() {
		return array(
			'AB' => 'Alberta',
			'BC' => 'Colombie-Britannique',
			'MB' => 'Manitoba',
			'NB' => 'Nouveau-Brunswick',
			'NL' => 'Terre-Neuve-et-Labrador',
			'NS' => 'Nouvelle-Écosse',
			'NT' => 'Territoires du Nord-Ouest',
			'NU' => 'Nunavut',
			'ON' => 'Ontario',
			'PE' => 'Île-du-Prince-Édouard',
			'QC' => 'Québec',
			'SK' => 'Saskatchewan',
			'YT' => 'Yukon',
		);
	}

	/** Local date/time in the language's style. */
	public static function datetime( $utc, $lang = null ) {
		if ( empty( $utc ) ) {
			return '—';
		}
		$lang = $lang ? $lang : self::lang();
		$ts   = strtotime( $utc . ' UTC' );
		if ( 'fr' === $lang ) {
			$months = array( '', 'janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre' );
			$d      = wp_date( 'j n Y G i', $ts );
			list( $day, $mon, $yr, $h, $min ) = explode( ' ', $d );
			return sprintf( '%s %s %s à %s h %s', $day, $months[ (int) $mon ], $yr, $h, $min );
		}
		return wp_date( 'F j, Y \a\t g:i a', $ts );
	}

	/** Date only: "March 10, 2027" / "10 mars 2027". */
	public static function date( $utc, $lang = null ) {
		if ( empty( $utc ) ) {
			return '—';
		}
		$lang = $lang ? $lang : self::lang();
		$ts   = strtotime( $utc . ' UTC' );
		if ( 'fr' === $lang ) {
			$months = array( '', 'janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre' );
			list( $day, $mon, $yr ) = explode( ' ', wp_date( 'j n Y', $ts ) );
			return sprintf( '%s %s %s', '1' === $day ? '1er' : $day, $months[ (int) $mon ], $yr );
		}
		return wp_date( 'F j, Y', $ts );
	}

	public static function num( $n, $lang = null, $dec = 0 ) {
		$lang = $lang ? $lang : self::lang();
		$n    = (float) $n;
		if ( 0 === $dec && floor( $n ) != $n ) {
			$dec = 2;
		}
		return 'fr' === $lang ? number_format( $n, $dec, ',', "\u{202F}" ) : number_format( $n, $dec, '.', ',' );
	}

	public static function pct( $n, $lang = null ) {
		$lang = $lang ? $lang : self::lang();
		return 'fr' === $lang ? self::num( $n, $lang, 1 ) . "\u{00A0}%" : self::num( $n, $lang, 1 ) . '%';
	}

	private static function strings() {
		static $s = null;
		if ( null !== $s ) {
			return $s;
		}
		$s = array(
			// Login.
			'verify_title'   => array( 'en' => 'Verify your email to vote', 'fr' => 'Confirmez votre courriel pour voter' ),
			'verify_intro'   => array( 'en' => 'Enter the email address registered for this meeting. We will send you a private link that signs you in to vote.', 'fr' => 'Entrez l’adresse courriel inscrite pour cette assemblée. Nous vous enverrons un lien privé qui vous permettra de voter.' ),
			'email_label'    => array( 'en' => 'Email address', 'fr' => 'Adresse courriel' ),
			'send_link'      => array( 'en' => 'Send my voting link', 'fr' => 'Envoyer mon lien de vote' ),
			'voting_as'      => array( 'en' => 'Voting as %s', 'fr' => 'Vous votez en tant que %s' ),
			'sign_out'       => array( 'en' => 'Sign out', 'fr' => 'Se déconnecter' ),
			'not_found'      => array( 'en' => 'Voting is not available: meeting not found.', 'fr' => 'Le vote n’est pas disponible : assemblée introuvable.' ),
			// Notices.
			'msg_sent'       => array( 'en' => 'If that email address is on the voter list for this meeting, a private voting link has been sent to it. Check your inbox (and spam folder). The link expires in 30 minutes.', 'fr' => 'Si cette adresse figure sur la liste des votants de cette assemblée, un lien de vote privé y a été envoyé. Vérifiez votre boîte de réception (et vos courriels indésirables). Le lien expire dans 30 minutes.' ),
			'msg_verified'   => array( 'en' => 'Your email has been verified. You can now vote.', 'fr' => 'Votre courriel a été confirmé. Vous pouvez maintenant voter.' ),
			'msg_badlink'    => array( 'en' => 'That voting link is invalid or has expired. Please request a new one below.', 'fr' => 'Ce lien de vote est invalide ou a expiré. Veuillez en demander un nouveau ci-dessous.' ),
			'msg_bademail'   => array( 'en' => 'Please enter a valid email address.', 'fr' => 'Veuillez entrer une adresse courriel valide.' ),
			'msg_rate'       => array( 'en' => 'Too many requests. Please wait a few minutes and try again.', 'fr' => 'Trop de demandes. Veuillez patienter quelques minutes avant de réessayer.' ),
			'msg_expired'    => array( 'en' => 'Your form expired. Please try again.', 'fr' => 'Votre formulaire a expiré. Veuillez réessayer.' ),
			'msg_session'    => array( 'en' => 'Your voting session has expired. Please verify your email again.', 'fr' => 'Votre session de vote a expiré. Veuillez confirmer votre courriel de nouveau.' ),
			'tab_page'       => array( 'en' => 'Committee page', 'fr' => 'Page du comité' ),
			'manage_denied'  => array( 'en' => 'Only this committee\'s chair and secretary can manage it.', 'fr' => 'Seules la présidence et le secrétariat du comité peuvent le gérer.' ),
			'manage_signin'  => array( 'en' => 'Sign in with your password to manage this committee.', 'fr' => 'Connectez-vous avec votre mot de passe pour gérer ce comité.' ),
			'ics_add'        => array( 'en' => 'Add to my calendar (.ics)', 'fr' => 'Ajouter à mon calendrier (.ics)' ),
			'sg_h'           => array( 'en' => 'Suggest an agenda item', 'fr' => 'Suggérer un point à l’ordre du jour' ),
			'sg_btn_open'    => array( 'en' => 'Suggest an agenda item', 'fr' => 'Suggérer un point à l’ordre du jour' ),
			'sg_title'       => array( 'en' => 'Title of the item', 'fr' => 'Titre du point' ),
			'sg_kind'        => array( 'en' => 'Kind of item:', 'fr' => 'Type de point :' ),
			'sg_body'        => array( 'en' => 'What it is about (optional)', 'fr' => 'De quoi il s’agit (facultatif)' ),
			'sg_motion'      => array( 'en' => 'Proposed motion', 'fr' => 'Proposition soumise' ),
			'sg_motion_ph'   => array( 'en' => 'THAT …', 'fr' => 'QUE …' ),
			'sg_url'         => array( 'en' => 'Link to a document (optional)', 'fr' => 'Lien vers un document (facultatif)' ),
			'sg_help'        => array( 'en' => 'The chair or secretary reviews suggestions and decides whether to add them to the agenda.', 'fr' => 'La présidence ou le secrétariat examine les suggestions et décide de les inscrire ou non à l’ordre du jour.' ),
			'sg_submit'      => array( 'en' => 'Send suggestion', 'fr' => 'Envoyer la suggestion' ),
			'sg_pending'     => array( 'en' => 'Your suggestion — awaiting review', 'fr' => 'Votre suggestion — en cours d’examen' ),
			'sg_accepted'    => array( 'en' => 'Your suggestion — added to the agenda', 'fr' => 'Votre suggestion — inscrite à l’ordre du jour' ),
			'sg_declined'    => array( 'en' => 'Your suggestion — not added', 'fr' => 'Votre suggestion — non retenue' ),
			'msg_sg_done'    => array( 'en' => 'Thank you — your agenda item suggestion has been sent to the chair and secretary.', 'fr' => 'Merci — votre suggestion a été transmise à la présidence et au secrétariat.' ),
			'msg_sg_empty'   => array( 'en' => 'Please give your suggestion a title.', 'fr' => 'Veuillez donner un titre à votre suggestion.' ),
			'msg_sg_closed'  => array( 'en' => 'Agenda suggestions are not open for this meeting.', 'fr' => 'Les suggestions ne sont pas acceptées pour cette réunion.' ),
			'msg_suggested'  => array( 'en' => 'Thank you — your addition is now in the meeting, marked “Awaiting review” until the meeting administrator reviews it.', 'fr' => 'Merci — votre ajout figure maintenant dans la réunion, marqué « En attente de révision » jusqu’à son examen par l’administrateur de la réunion.' ),
			'msg_suggest_empty' => array( 'en' => 'Please write something before submitting.', 'fr' => 'Veuillez écrire quelque chose avant de soumettre.' ),
			'msg_suggest_closed' => array( 'en' => 'Suggestions can no longer be added: these minutes have been approved.', 'fr' => 'Il n’est plus possible d’ajouter des suggestions : ce procès-verbal a été adopté.' ),
			'min_h'          => array( 'en' => 'Minutes', 'fr' => 'Procès-verbal' ),
			'min_general'    => array( 'en' => 'General notes for the minutes', 'fr' => 'Notes générales au procès-verbal' ),
			'min_draft'      => array( 'en' => 'Draft — not yet approved', 'fr' => 'Provisoire — non encore adopté' ),
			'min_awaiting'   => array( 'en' => 'Your suggestion — awaiting approval', 'fr' => 'Votre suggestion — en attente d’approbation' ),
			'min_declined'   => array( 'en' => 'Your suggestion — not included', 'fr' => 'Votre suggestion — non retenue' ),
			'suggest_item'   => array( 'en' => 'Add to the minutes for this item', 'fr' => 'Ajouter au procès-verbal pour ce point' ),
			'suggest_general' => array( 'en' => 'Add to the minutes', 'fr' => 'Ajouter au procès-verbal' ),
			'add_min_short'  => array( 'en' => 'Add to minutes', 'fr' => 'Ajouter au procès-verbal' ),
			'choose_item'    => array( 'en' => 'Agenda item:', 'fr' => 'Point de l’ordre du jour :' ),
			'choose_item_ph' => array( 'en' => '— Choose the item —', 'fr' => '— Choisir le point —' ),
			'general_opt'    => array( 'en' => 'General (not about a specific item)', 'fr' => 'Général (ne concerne pas un point précis)' ),
			'msg_suggest_noitem' => array( 'en' => 'Please choose the agenda item your addition belongs to.', 'fr' => 'Veuillez choisir le point de l’ordre du jour auquel se rapporte votre ajout.' ),
			'suggest_help'   => array( 'en' => 'Your addition appears in the meeting right away with your name and branch, marked “Awaiting review”. The meeting administrator reviews it, and may edit it, before it becomes part of the final minutes.', 'fr' => 'Votre ajout apparaît tout de suite dans la réunion avec votre nom et votre section, marqué « En attente de révision ». L’administrateur de la réunion l’examine, et peut le modifier, avant qu’il ne fasse partie du procès-verbal définitif.' ),
			'suggest_btn'    => array( 'en' => 'Submit suggestion', 'fr' => 'Soumettre la suggestion' ),
			'msg_here'       => array( 'en' => 'Thank you — your attendance is recorded.', 'fr' => 'Merci — votre présence est enregistrée.' ),
			'msg_here_closed' => array( 'en' => 'Attendance can be recorded from 30 minutes before the meeting starts until it ends.', 'fr' => 'La présence peut être enregistrée à partir de 30 minutes avant le début de la réunion jusqu’à sa fin.' ),
			'here_btn'       => array( 'en' => 'I’m here — record my attendance', 'fr' => 'Je suis présent(e) — enregistrer ma présence' ),
			'here_prompt'    => array( 'en' => 'Joining the meeting? Let the secretary know you are here:', 'fr' => 'Vous participez à la réunion? Indiquez au secrétariat que vous êtes là :' ),
			'here_done'      => array( 'en' => 'You are recorded as present (since %s).', 'fr' => 'Vous êtes inscrit(e) comme présent(e) (depuis %s).' ),
			'here_manual'    => array( 'en' => 'Attendance at this meeting is recorded by the secretary.', 'fr' => 'La présence à cette réunion est enregistrée par le secrétariat.' ),
			'elig_absent_confirm' => array( 'en' => 'You are not recorded as present yet. Only members recorded as present can vote: click “I’m here” above.', 'fr' => 'Vous n’êtes pas encore inscrit(e) comme présent(e). Seuls les membres présents peuvent voter : cliquez sur « Je suis présent(e) » ci-dessus.' ),
			'msg_voted'      => array( 'en' => 'Thank you — your vote has been received.', 'fr' => 'Merci — votre vote a été reçu.' ),
			'msg_loggedout'  => array( 'en' => 'You have signed out.', 'fr' => 'Vous êtes déconnecté.' ),
			'msg_closed'     => array( 'en' => 'This ballot is not open for voting.', 'fr' => 'Ce scrutin n’est pas ouvert au vote.' ),
			'msg_invalid'    => array( 'en' => 'Invalid selection.', 'fr' => 'Sélection invalide.' ),
			'msg_choose'     => array( 'en' => 'Please make a selection before submitting.', 'fr' => 'Veuillez faire un choix avant de soumettre.' ),
			'msg_toomany'    => array( 'en' => 'You may select at most %d.', 'fr' => 'Vous pouvez choisir au plus %d.' ),
			'msg_dupe'       => array( 'en' => 'Your vote on this ballot has already been received.', 'fr' => 'Votre vote sur ce scrutin a déjà été reçu.' ),
			'msg_dupe_block' => array( 'en' => 'Your Branch’s block vote on this ballot has already been received.', 'fr' => 'Le vote en bloc de votre section sur ce scrutin a déjà été reçu.' ),
			'msg_nobranch'   => array( 'en' => 'This ballot is voted by Provincial/Territorial Branches, and you are not registered as a delegate of a Branch. Please contact the meeting secretary.', 'fr' => 'Ce scrutin est voté par les sections provinciales et territoriales, et vous n’êtes pas inscrit comme délégué d’une section. Veuillez communiquer avec le secrétaire d’assemblée.' ),
			'msg_noweight'   => array( 'en' => 'No voting weight is assigned to you for this ballot. Please contact the meeting secretary.', 'fr' => 'Aucun droit de vote ne vous est attribué pour ce scrutin. Veuillez communiquer avec le secrétaire d’assemblée.' ),
			'msg_nonvoting'  => array( 'en' => 'You are attending without a vote, so you cannot vote on this item.', 'fr' => 'Vous assistez sans droit de vote; vous ne pouvez donc pas voter sur ce point.' ),
			'msg_notpresent' => array( 'en' => 'Only members recorded as present can vote. Please ask the secretary to record your attendance.', 'fr' => 'Seuls les membres inscrits comme présents peuvent voter. Veuillez demander au secrétaire d’inscrire votre présence.' ),
			'msg_error'      => array( 'en' => 'Your vote could not be recorded. Please try again.', 'fr' => 'Votre vote n’a pas pu être enregistré. Veuillez réessayer.' ),
			// Ballots.
			'c_not_found'    => array( 'en' => 'Committee not found.', 'fr' => 'Comité introuvable.' ),
			'c_open'         => array( 'en' => 'Open committee', 'fr' => 'Comité ouvert' ),
			'c_closed'       => array( 'en' => 'Closed committee', 'fr' => 'Comité à huis clos' ),
			'msg_csent'      => array( 'en' => 'If that email address belongs to a member of this committee, a private sign-in link has been sent to it. The link expires in 30 minutes.', 'fr' => 'Si cette adresse appartient à un membre de ce comité, un lien de connexion privé y a été envoyé. Le lien expire dans 30 minutes.' ),
			'send_signin'    => array( 'en' => 'Send my sign-in link', 'fr' => 'Envoyer mon lien de connexion' ),
			'msg_cverified'  => array( 'en' => 'You are signed in.', 'fr' => 'Vous êtes connecté.' ),
			'signed_in_as'   => array( 'en' => 'Signed in as %s', 'fr' => 'Connecté en tant que %s' ),
			'manage_committee' => array( 'en' => 'Manage this committee', 'fr' => 'Gérer ce comité' ),
			'members_signin' => array( 'en' => 'Committee members: sign in', 'fr' => 'Membres du comité : connexion' ),
			'signin_password'=> array( 'en' => 'Sign in with email and password', 'fr' => 'Se connecter avec courriel et mot de passe' ),
			'signin_or_link' => array( 'en' => 'No password, or forgot it? Get a private sign-in link by email — no reset needed:', 'fr' => 'Pas de mot de passe, ou oublié? Recevez un lien de connexion privé par courriel — sans réinitialisation :' ),
			'msg_pwset'      => array( 'en' => 'Your password is set and you are signed in.', 'fr' => 'Votre mot de passe est enregistré et vous êtes connecté.' ),
			'lost_meeting_hint' => array( 'en' => 'Just need to get into your committee’s meeting? You don’t need a new password: ask for a private sign-in link by email instead.', 'fr' => 'Vous voulez seulement accéder à la réunion de votre comité? Inutile de changer votre mot de passe : demandez plutôt un lien de connexion privé par courriel.' ),
			'lost_meeting_link' => array( 'en' => 'Get a sign-in link', 'fr' => 'Recevoir un lien de connexion' ),
			'tor'            => array( 'en' => 'Terms of reference', 'fr' => 'Mandat' ),
			'doc_count'      => array( 'en' => '%d documents', 'fr' => '%d documents' ),
			'doc_count_1'    => array( 'en' => '1 document', 'fr' => '1 document' ),
			'members'        => array( 'en' => 'Members', 'fr' => 'Membres' ),
			'meetings_upcoming' => array( 'en' => 'Upcoming meetings', 'fr' => 'Réunions à venir' ),
			'meetings_past'  => array( 'en' => 'Past meetings', 'fr' => 'Réunions passées' ),
			'none_upcoming'  => array( 'en' => 'No upcoming meetings.', 'fr' => 'Aucune réunion à venir.' ),
			'none_past'      => array( 'en' => 'No past meetings.', 'fr' => 'Aucune réunion passée.' ),
			'none_published' => array( 'en' => 'No approved minutes have been published yet.', 'fr' => 'Aucun procès-verbal approuvé n’a encore été publié.' ),
			'm_scheduled'    => array( 'en' => 'Scheduled', 'fr' => 'Prévue' ),
			'm_in_progress'  => array( 'en' => 'In progress', 'fr' => 'En cours' ),
			'm_adjourned'    => array( 'en' => 'Adjourned', 'fr' => 'Levée' ),
			'minutes_approved' => array( 'en' => 'Minutes (approved)', 'fr' => 'Procès-verbal (approuvé)' ),
			'minutes_draft'  => array( 'en' => 'Minutes (draft)', 'fr' => 'Procès-verbal (ébauche)' ),
			'minutes_private'=> array( 'en' => 'These minutes are not public yet. They are published once approved at a later meeting.', 'fr' => 'Ce procès-verbal n’est pas encore public. Il sera publié une fois approuvé lors d’une réunion ultérieure.' ),
			'all_meetings'   => array( 'en' => 'All meetings', 'fr' => 'Toutes les réunions' ),
			'agenda_members_only' => array( 'en' => 'The agenda of this meeting is available to committee members and invited guests only. Sign in above.', 'fr' => 'L’ordre du jour de cette réunion n’est accessible qu’aux membres du comité et aux personnes invitées. Connectez-vous ci-dessus.' ),
			'agenda_not_published' => array( 'en' => 'The agenda for this meeting has not been published yet.', 'fr' => 'L’ordre du jour de cette réunion n’a pas encore été publié.' ),
			'elig_ok'        => array( 'en' => 'You can vote at this meeting.', 'fr' => 'Vous pouvez voter à cette réunion.' ),
			'elig_guest'     => array( 'en' => 'You are attending as a guest (no vote).', 'fr' => 'Vous assistez à titre d’invité (sans droit de vote).' ),
			'elig_nonvoting' => array( 'en' => 'You are a non-voting member of this committee.', 'fr' => 'Vous êtes membre sans droit de vote de ce comité.' ),
			'elig_absent'    => array( 'en' => 'You are not recorded as present. Only members recorded as present can vote; ask the secretary to record your attendance.', 'fr' => 'Vous n’êtes pas inscrit comme présent. Seuls les membres inscrits comme présents peuvent voter; demandez au secrétaire d’inscrire votre présence.' ),
			'vote_open_public' => array( 'en' => 'Voting is open to committee members.', 'fr' => 'Le vote est ouvert aux membres du comité.' ),
			'vote_open_not_you' => array( 'en' => 'Voting is open, but you are not eligible to vote on this item.', 'fr' => 'Le vote est ouvert, mais vous n’êtes pas admissible à voter sur ce point.' ),
			'attachments'    => array( 'en' => 'Attachments', 'fr' => 'Pièces jointes' ),
			'doc_signin'     => array( 'en' => 'This document is available only to voters signed in to this meeting.', 'fr' => 'Ce document n’est accessible qu’aux votants connectés à cette assemblée.' ),
			'doc_signin_link'=> array( 'en' => 'Go to the voting page to sign in', 'fr' => 'Aller à la page de vote pour vous connecter' ),
			'doc_missing'    => array( 'en' => 'Document not found.', 'fr' => 'Document introuvable.' ),
			'agenda'         => array( 'en' => 'Agenda', 'fr' => 'Ordre du jour' ),
			'now_current'    => array( 'en' => 'Now under consideration', 'fr' => 'Point en cours' ),
			'motion_lbl'     => array( 'en' => 'Motion', 'fr' => 'Proposition' ),
			'moved_by'       => array( 'en' => 'Moved by %s', 'fr' => 'Proposée par %s' ),
			'pv_name'        => array( 'en' => 'Preview: voting member', 'fr' => 'Aperçu : membre votant' ),
			'pv_title'       => array( 'en' => 'Member preview.', 'fr' => 'Aperçu membre.' ),
			'pv_text'        => array( 'en' => 'This is what a voting member who is present sees. It updates as the meeting moves on. Nothing you click here is recorded.', 'fr' => 'Voici ce que voit un membre votant présent. La page suit le déroulement de la réunion. Rien de ce que vous cliquez ici n’est enregistré.' ),
			'pv_close'       => array( 'en' => 'Leave the preview', 'fr' => 'Quitter l’aperçu' ),
			'msg_preview'    => array( 'en' => 'This is a preview — nothing was recorded.', 'fr' => 'Ceci est un aperçu — rien n’a été enregistré.' ),
			'tv_name'        => array( 'en' => 'Test voter', 'fr' => 'Votant test' ),
			'tv_title'       => array( 'en' => 'Test voter.', 'fr' => 'Votant test.' ),
			'tv_text'        => array( 'en' => 'You are acting as a voting member who is present. Your votes, motions and notes really count in this test, and Reset on the meeting screen erases them.', 'fr' => 'Vous agissez comme un membre votant présent. Vos votes, motions et notes comptent réellement dans ce test, et la réinitialisation sur l’écran de la réunion les efface.' ),
			'tv_close'       => array( 'en' => 'Stop acting as the test voter', 'fr' => 'Cesser d’agir comme votant test' ),
			'join_title'     => array( 'en' => 'Join this meeting', 'fr' => 'Se joindre à cette réunion' ),
			'join_help'      => array( 'en' => 'Enter your email address. If you are on this meeting’s list, we will email you a 6-digit code to get in.', 'fr' => 'Entrez votre adresse courriel. Si vous figurez sur la liste de cette réunion, nous vous enverrons par courriel un code à 6 chiffres pour entrer.' ),
			'join_send_code' => array( 'en' => 'Email me a code', 'fr' => 'M’envoyer un code' ),
			'join_code_help' => array( 'en' => 'If %s is on this meeting’s list, a 6-digit code is on its way. It works for 15 minutes.', 'fr' => 'Si %s figure sur la liste de cette réunion, un code à 6 chiffres est en route. Il est valable 15 minutes.' ),
			'join_code_label' => array( 'en' => '6-digit code', 'fr' => 'Code à 6 chiffres' ),
			'join_enter'     => array( 'en' => 'Enter the meeting', 'fr' => 'Entrer dans la réunion' ),
			'join_other_email' => array( 'en' => 'Use a different email address or send a new code', 'fr' => 'Utiliser une autre adresse ou recevoir un nouveau code' ),
			'join_password'  => array( 'en' => 'Have a password?', 'fr' => 'Vous avez un mot de passe?' ),
			'code_mail_subject' => array( 'en' => 'is your meeting code', 'fr' => 'est votre code de réunion' ),
			'code_mail_use'  => array( 'en' => 'Your code to join %s:', 'fr' => 'Votre code pour vous joindre à %s :' ),
			'code_mail_expires' => array( 'en' => 'Type it on the meeting page. It works once, for 15 minutes.', 'fr' => 'Saisissez-le sur la page de la réunion. Il fonctionne une seule fois, pendant 15 minutes.' ),
			'msg_code_sent'  => array( 'en' => 'Check your email for the 6-digit code.', 'fr' => 'Consultez vos courriels pour le code à 6 chiffres.' ),
			'msg_code_bad'   => array( 'en' => 'That code isn’t right or has expired. Check the latest email, or send a new code.', 'fr' => 'Ce code est inexact ou expiré. Vérifiez le dernier courriel, ou demandez un nouveau code.' ),
			'msg_code_rate'  => array( 'en' => 'Too many tries. Send a new code, or wait 15 minutes.', 'fr' => 'Trop d’essais. Demandez un nouveau code, ou attendez 15 minutes.' ),
			'msg_join_restart' => array( 'en' => 'Enter the email address to send the code to.', 'fr' => 'Entrez l’adresse courriel où envoyer le code.' ),
			'min_review'     => array( 'en' => 'Awaiting review', 'fr' => 'En attente de révision' ),
			'min_you'        => array( 'en' => 'you', 'fr' => 'vous' ),
			'cand_h'         => array( 'en' => 'Candidates', 'fr' => 'Candidats' ),
			'cand_seats'     => array( 'en' => '%d to be elected', 'fr' => '%d à élire' ),
			'choices_h'      => array( 'en' => 'Choices', 'fr' => 'Choix' ),
			'choices_up_to'  => array( 'en' => 'choose up to %d', 'fr' => 'jusqu’à %d choix' ),
			'mv_prompt_move' => array( 'en' => 'This motion needs a mover. Any voting member can move it — click below.', 'fr' => 'Cette motion doit être proposée. Tout membre votant peut la proposer — cliquez ci-dessous.' ),
			'mv_prompt_second' => array( 'en' => 'This motion has been moved and needs a seconder. Any other voting member can second it — click below.', 'fr' => 'Cette motion a été proposée et doit être appuyée. Tout autre membre votant peut l’appuyer — cliquez ci-dessous.' ),
			'mv_sending'     => array( 'en' => 'Recording…', 'fr' => 'Enregistrement…' ),
			'mv_bar_move'    => array( 'en' => '✋ Item %s needs a mover', 'fr' => '✋ Le point %s doit être proposé' ),
			'mv_bar_second'  => array( 'en' => '✋ Item %s needs a seconder', 'fr' => '✋ Le point %s doit être appuyé' ),
			'mv_bar_go'      => array( 'en' => 'Go there', 'fr' => 'Y aller' ),
			'lb_committee'   => array( 'en' => 'Leaderboard', 'fr' => 'Palmarès' ),
			'lb_meeting'     => array( 'en' => 'Leaderboard for this meeting', 'fr' => 'Palmarès de cette réunion' ),
			'lb_meetings'    => array( 'en' => '%d meetings held', 'fr' => '%d réunions tenues' ),
			'lb_meetings_1'  => array( 'en' => '1 meeting held', 'fr' => '1 réunion tenue' ),
			'lb_present'     => array( 'en' => '%d members present', 'fr' => '%d membres présents' ),
			'lb_attend'      => array( 'en' => 'Most meetings attended', 'fr' => 'Le plus de réunions' ),
			'lb_moved'       => array( 'en' => 'Most motions moved', 'fr' => 'Le plus de motions proposées' ),
			'lb_seconded'    => array( 'en' => 'Most motions seconded', 'fr' => 'Le plus de motions appuyées' ),
			'lb_votes'       => array( 'en' => 'Most votes cast', 'fr' => 'Le plus de votes exprimés' ),
			'lb_of'          => array( 'en' => '%1$d of %2$d', 'fr' => '%1$d sur %2$d' ),
			'lb_more'        => array( 'en' => '…and %d more', 'fr' => '…et %d autres' ),
			'lb_more_1'      => array( 'en' => '…and 1 more', 'fr' => '…et 1 autre' ),
			'lb_none'        => array( 'en' => 'Nobody yet.', 'fr' => 'Personne pour l’instant.' ),
			'lb_time'        => array( 'en' => 'Meeting time', 'fr' => 'Durée des réunions' ),
			'lb_length'      => array( 'en' => 'Length: %s', 'fr' => 'Durée : %s' ),
			'lb_t_total'     => array( 'en' => 'Total', 'fr' => 'Total' ),
			'lb_t_avg'       => array( 'en' => 'Average meeting', 'fr' => 'Réunion moyenne' ),
			'lb_t_long'      => array( 'en' => 'Longest', 'fr' => 'La plus longue' ),
			'lb_t_short'     => array( 'en' => 'Shortest', 'fr' => 'La plus courte' ),
			'lb_t_timed'     => array( 'en' => '%1$d of %2$d meetings timed', 'fr' => '%1$d réunions chronométrées sur %2$d' ),
			'lb_t_this'      => array( 'en' => 'This meeting', 'fr' => 'Cette réunion' ),
			'lb_t_cmp'       => array( 'en' => 'Committee average', 'fr' => 'Moyenne du comité' ),
			'lb_t_note'      => array( 'en' => 'Meeting time runs from “Start meeting” to adjournment.', 'fr' => 'La durée va du début de la réunion à la levée.' ),
			'lb_note'        => array( 'en' => 'Counts members on the meeting lists (not guests). Votes count the ballots taken part in, never how anyone voted.', 'fr' => 'Compte les membres inscrits aux réunions (pas les invités). Les votes comptent les scrutins auxquels chacun a participé, jamais le sens du vote.' ),
			'msg_pu_saved'   => array( 'en' => 'Update posted to the project.', 'fr' => 'Mise à jour publiée dans le projet.' ),
			'msg_pu_deleted' => array( 'en' => 'Update deleted.', 'fr' => 'Mise à jour supprimée.' ),
			'msg_pu_empty'   => array( 'en' => 'Write the update first.', 'fr' => 'Rédigez d’abord la mise à jour.' ),
			'msg_pu_denied'  => array( 'en' => 'Only members of this committee can post project updates. Sign in first.', 'fr' => 'Seuls les membres de ce comité peuvent publier des mises à jour. Connectez-vous d’abord.' ),
			'card_signin'    => array( 'en' => 'Sign in with my membership card', 'fr' => 'Me connecter avec ma carte de membre' ),
			'card_signin_help' => array( 'en' => 'Opens your camera: hold your Boxing Canada membership card’s QR code up to it.', 'fr' => 'Ouvre votre caméra : présentez-lui le code QR de votre carte de membre de Boxe Canada.' ),
			'card_scan_title' => array( 'en' => 'Scan your membership card', 'fr' => 'Balayez votre carte de membre' ),
			'card_checking'  => array( 'en' => 'Checking your card…', 'fr' => 'Vérification de votre carte…' ),
			'card_failed'    => array( 'en' => 'The card could not be checked. Reload the page and try again.', 'fr' => 'La carte n’a pas pu être vérifiée. Rechargez la page et réessayez.' ),
			'card_rate'      => array( 'en' => 'Too many tries. Wait 15 minutes, or use your email address instead.', 'fr' => 'Trop d’essais. Attendez 15 minutes ou utilisez plutôt votre adresse courriel.' ),
			'card_off'       => array( 'en' => 'Membership card sign-in is not available for this committee.', 'fr' => 'La connexion par carte de membre n’est pas offerte pour ce comité.' ),
			'card_not_current' => array( 'en' => 'This card belongs to %s, but the membership is not current, so it can’t be used to sign in. Use your email address instead.', 'fr' => 'Cette carte appartient à %s, mais l’adhésion n’est pas en règle; elle ne peut donc pas servir à se connecter. Utilisez plutôt votre adresse courriel.' ),
			'card_not_listed' => array( 'en' => 'This card belongs to %s, but the email address on your membership isn’t on this committee’s or this meeting’s list. Ask the chair or secretary, or use the email address they have for you.', 'fr' => 'Cette carte appartient à %s, mais l’adresse courriel de votre adhésion ne figure pas sur la liste de ce comité ni de cette réunion. Adressez-vous à la présidence ou au secrétariat, ou utilisez l’adresse courriel qu’ils ont pour vous.' ),
			'card_welcome'   => array( 'en' => 'Welcome, %s — you are signed in.', 'fr' => 'Bienvenue, %s — vous êtes connecté.' ),
			'manage_meeting' => array( 'en' => 'Manage this meeting', 'fr' => 'Gérer cette réunion' ),
			'mv_move'        => array( 'en' => 'I move this motion', 'fr' => 'Je propose cette motion' ),
			'mv_second'      => array( 'en' => 'I second this motion', 'fr' => 'J’appuie cette motion' ),
			'mv_withdraw'    => array( 'en' => 'Withdraw', 'fr' => 'Retirer' ),
			'mv_you_moved'   => array( 'en' => 'You moved this motion.', 'fr' => 'Vous avez proposé cette motion.' ),
			'mv_you_seconded' => array( 'en' => 'You seconded this motion.', 'fr' => 'Vous avez appuyé cette motion.' ),
			'mv_wait'        => array( 'en' => 'Available when this item is before the meeting.', 'fr' => 'Disponible lorsque ce point est à l’étude.' ),
			'mv_need_mover'  => array( 'en' => 'A motion needs a mover before it can be seconded.', 'fr' => 'Une motion doit être proposée avant d’être appuyée.' ),
			'msg_mv_moved'   => array( 'en' => 'You are recorded as the mover of this motion.', 'fr' => 'Vous êtes inscrit comme proposeur de cette motion.' ),
			'msg_mv_seconded' => array( 'en' => 'You are recorded as the seconder of this motion.', 'fr' => 'Vous êtes inscrit comme appuyeur de cette motion.' ),
			'msg_mv_withdrawn' => array( 'en' => 'Withdrawn.', 'fr' => 'Retiré.' ),
			'msg_mv_taken'   => array( 'en' => 'Someone else got there first — the motion already has a mover or seconder.', 'fr' => 'Quelqu’un d’autre a été plus rapide — la motion a déjà une personne qui la propose ou l’appuie.' ),
			'msg_mv_self'    => array( 'en' => 'You moved this motion, so someone else must second it.', 'fr' => 'Vous avez proposé cette motion; une autre personne doit l’appuyer.' ),
			'msg_mv_notnow'  => array( 'en' => 'This can only be done while the item is before the meeting and before the vote opens.', 'fr' => 'Possible seulement lorsque le point est à l’étude et avant l’ouverture du vote.' ),
			'msg_mv_novote'  => array( 'en' => 'Only voting members can move or second a motion.', 'fr' => 'Seuls les membres votants peuvent proposer ou appuyer une motion.' ),
			'seconded_by'    => array( 'en' => 'seconded by %s', 'fr' => 'appuyée par %s' ),
			'as_amended'     => array( 'en' => 'as amended', 'fr' => 'telle que modifiée' ),
			'if_carried'     => array( 'en' => 'If carried, the motion will read:', 'fr' => 'Si l’amendement est adopté, la proposition se lira ainsi :' ),
			'change'         => array( 'en' => 'Proposed change', 'fr' => 'Modification proposée' ),
			'amendments'     => array( 'en' => 'Amendments', 'fr' => 'Amendements' ),
			'item_discussed' => array( 'en' => 'Discussed', 'fr' => 'Discussion terminée' ),
			'item_presented' => array( 'en' => 'Report presented', 'fr' => 'Rapport présenté' ),
			'item_done'      => array( 'en' => 'Done', 'fr' => 'Terminé' ),
			'amend_first'    => array( 'en' => 'The amendment is decided first; the vote on the main motion opens afterwards.', 'fr' => 'L’amendement est tranché d’abord; le vote sur la proposition principale suivra.' ),
			'badge_open'     => array( 'en' => 'Voting open', 'fr' => 'Vote en cours' ),
			'badge_todo'     => array( 'en' => 'Your vote is needed', 'fr' => 'Votre vote est requis' ),
			'badge_closed'   => array( 'en' => 'Voting closed', 'fr' => 'Vote terminé' ),
			'badge_final'    => array( 'en' => 'Final', 'fr' => 'Final' ),
			'show_details'   => array( 'en' => 'Show details', 'fr' => 'Afficher les détails' ),
			'test_title'     => array( 'en' => 'TEST MODE —', 'fr' => 'MODE ESSAI —' ),
			'test_text'      => array( 'en' => 'this meeting is a rehearsal. Votes, decisions and notes are not official and will be erased.', 'fr' => 'cette réunion est une répétition. Les votes, décisions et notes ne sont pas officiels et seront effacés.' ),
			'hide_details'   => array( 'en' => 'Hide details', 'fr' => 'Masquer les détails' ),
			'none_open'      => array( 'en' => 'No ballots are open yet.', 'fr' => 'Aucun scrutin n’est encore ouvert.' ),
			'auto_refresh'   => array( 'en' => 'This page refreshes automatically.', 'fr' => 'Cette page s’actualise automatiquement.' ),
			'updates_wait'   => array( 'en' => 'There are updates on this page. They will appear after you submit your vote.', 'fr' => 'Cette page comporte des mises à jour. Elles s’afficheront après la soumission de votre vote.' ),
			'secret'         => array( 'en' => 'Secret ballot', 'fr' => 'Scrutin secret' ),
			'recorded'       => array( 'en' => 'Recorded vote', 'fr' => 'Vote consigné' ),
			'select_one'     => array( 'en' => 'Select one', 'fr' => 'Choisissez une option' ),
			'select_up_to'   => array( 'en' => 'Select up to %d', 'fr' => 'Choisissez jusqu’à %d' ),
			'abstain_elec'   => array( 'en' => 'I abstain', 'fr' => 'Je m’abstiens' ),
			'submit'         => array( 'en' => 'Submit vote', 'fr' => 'Soumettre mon vote' ),
			'confirm'        => array( 'en' => 'Submit your vote? It cannot be changed afterwards.', 'fr' => 'Soumettre votre vote? Il ne pourra pas être modifié par la suite.' ),
			'closes'         => array( 'en' => 'Voting closes %s', 'fr' => 'Le vote se termine le %s' ),
			'received'       => array( 'en' => 'Your vote on this ballot has been received.', 'fr' => 'Votre vote sur ce scrutin a été reçu.' ),
			'received_block' => array( 'en' => 'Your Branch’s block vote (%2$s for %1$s) has been received.', 'fr' => 'Le vote en bloc de votre section (%2$s pour %1$s) a été reçu.' ),
			'cast_by_other'  => array( 'en' => '%1$s’s block (%2$s) has already been cast by %3$s.', 'fr' => 'Le bloc de %1$s (%2$s) a déjà été exprimé par %3$s.' ),
			'n_votes'        => array( 'en' => '%s votes', 'fr' => '%s voix' ),
			'one_vote'       => array( 'en' => '1 vote', 'fr' => '1 voix' ),
			'another_del'    => array( 'en' => 'another delegate', 'fr' => 'un autre délégué' ),
			'not_delegate'   => array( 'en' => 'This ballot is voted by Provincial/Territorial Branches. You are not registered as a delegate of a Branch, so you cannot vote on it.', 'fr' => 'Ce scrutin est voté par les sections provinciales et territoriales. Vous n’êtes pas inscrit comme délégué d’une section et ne pouvez donc pas y voter.' ),
			'block_info'     => array( 'en' => 'You are voting for %1$s (Class %2$s Member): %3$s, cast as one block. The first delegate of your Branch to submit casts the whole block for the Branch.', 'fr' => 'Vous votez pour %1$s (membre de catégorie %2$s) : %3$s, exprimées en un seul bloc. Le premier délégué de votre section à soumettre son vote exprime tout le bloc pour la section.' ),
			'closed_wait'    => array( 'en' => 'Voting on this ballot is closed.', 'fr' => 'Le vote sur ce scrutin est terminé.' ),
			// Options.
			'opt_for'        => array( 'en' => 'In favour', 'fr' => 'Pour' ),
			'opt_against'    => array( 'en' => 'Opposed', 'fr' => 'Contre' ),
			'opt_abstain'    => array( 'en' => 'Abstain', 'fr' => 'Abstention' ),
			// Results.
			'results'        => array( 'en' => 'Results', 'fr' => 'Résultats' ),
			'all_received'   => array( 'en' => 'All votes have been received.', 'fr' => 'Tous les votes ont été reçus.' ),
			'still_open'     => array( 'en' => 'Voting remains open until the Chair closes the ballot.', 'fr' => 'Le vote demeure ouvert jusqu’à ce que la présidence ferme le scrutin.' ),
			'votes_col'      => array( 'en' => 'Votes', 'fr' => 'Voix' ),
			'abstentions'    => array( 'en' => 'Abstentions: %s (not counted as votes cast)', 'fr' => 'Abstentions : %s (non comptées comme voix exprimées)' ),
			'turnout_w'      => array( 'en' => '%1$s of %2$s Branches voted, casting %3$s of %4$s votes.', 'fr' => '%1$s sections sur %2$s ont voté, exprimant %3$s voix sur %4$s.' ),
			'turnout_e'      => array( 'en' => '%1$s of %2$s eligible voters voted.', 'fr' => '%1$s votants admissibles sur %2$s ont voté.' ),
			'rule_majority'  => array( 'en' => 'Required to carry: a majority of the votes cast.', 'fr' => 'Requis pour l’adoption : la majorité des voix exprimées.' ),
			'rule_twothirds' => array( 'en' => 'Required to carry: at least two-thirds (2/3) of the votes cast (special resolution).', 'fr' => 'Requis pour l’adoption : au moins les deux tiers (2/3) des voix exprimées (résolution extraordinaire).' ),
			'carried'        => array( 'en' => 'The motion is CARRIED.', 'fr' => 'La proposition est ADOPTÉE.' ),
			'defeated'       => array( 'en' => 'The motion is DEFEATED.', 'fr' => 'La proposition est REJETÉE.' ),
			'carried_amd'    => array( 'en' => 'The motion, as amended, is CARRIED.', 'fr' => 'La proposition, telle que modifiée, est ADOPTÉE.' ),
			'defeated_amd'   => array( 'en' => 'The motion, as amended, is DEFEATED.', 'fr' => 'La proposition, telle que modifiée, est REJETÉE.' ),
			'amend_carried'  => array( 'en' => 'The amendment is CARRIED.', 'fr' => 'L’amendement est ADOPTÉ.' ),
			'amend_defeated' => array( 'en' => 'The amendment is DEFEATED.', 'fr' => 'L’amendement est REJETÉ.' ),
			'subst_carried'  => array( 'en' => 'The substitute motion is CARRIED.', 'fr' => 'La proposition de remplacement est ADOPTÉE.' ),
			'subst_defeated' => array( 'en' => 'The substitute motion is DEFEATED.', 'fr' => 'La proposition de remplacement est REJETÉE.' ),
			'motion_detail'  => array( 'en' => '%1$s in favour (%2$s) and %3$s opposed (%4$s) of %5$s votes cast.', 'fr' => '%1$s pour (%2$s) et %3$s contre (%4$s), sur %5$s voix exprimées.' ),
			'no_quorum'        => array( 'en' => 'Not decided — no quorum', 'fr' => 'Non tranchée — quorum non atteint' ),
			'no_quorum_detail' => array( 'en' => 'Only %1$d voting member(s) voted; %2$d needed to vote for a decision (quorum).', 'fr' => 'Seulement %1$d membre(s) votant(s) ont voté; il en fallait %2$d pour une décision (quorum).' ),
			'confirm_async'    => array( 'en' => 'Submit your vote? You can change it until the meeting closes.', 'fr' => 'Soumettre votre vote? Vous pourrez le modifier jusqu’à la clôture de la réunion.' ),
			'received_async'   => array( 'en' => 'Your vote has been received: %s. You can change it until the meeting closes.', 'fr' => 'Votre vote a été reçu : %s. Vous pouvez le modifier jusqu’à la clôture de la réunion.' ),
			'change_vote'      => array( 'en' => 'Change my vote', 'fr' => 'Modifier mon vote' ),
			'abstained'        => array( 'en' => 'abstained', 'fr' => 'abstention' ),
			'cm_add'           => array( 'en' => 'Add a comment on this item', 'fr' => 'Ajouter un commentaire sur ce point' ),
			'cm_general'       => array( 'en' => 'Add a general comment', 'fr' => 'Ajouter un commentaire général' ),
			'cm_help'          => array( 'en' => 'Your comment appears right away with your name and branch, for everyone at the meeting to read. The secretary reviews comments for the minutes after the meeting closes.', 'fr' => 'Votre commentaire apparaît tout de suite avec votre nom et votre section, pour tous les participants. Le secrétariat examine les commentaires pour le procès-verbal après la clôture.' ),
			'cm_btn'           => array( 'en' => 'Post comment', 'fr' => 'Publier le commentaire' ),
			'cm_h'             => array( 'en' => 'Comments', 'fr' => 'Commentaires' ),
			'tie_defeated'   => array( 'en' => 'The vote is tied; a tied motion is defeated.', 'fr' => 'Le vote est à égalité; une proposition à égalité est rejetée.' ),
			'no_votes'       => array( 'en' => 'No votes were cast.', 'fr' => 'Aucune voix n’a été exprimée.' ),
			'elected_one'    => array( 'en' => 'The following candidate is declared ELECTED:', 'fr' => 'La personne candidate suivante est déclarée ÉLUE :' ),
			'elected_many'   => array( 'en' => 'The following candidates are declared ELECTED:', 'fr' => 'Les personnes candidates suivantes sont déclarées ÉLUES :' ),
			'elec_tie'       => array( 'en' => 'There is a tie for the final seat between: %s. The tie must be resolved in accordance with the by-laws.', 'fr' => 'Il y a égalité pour le dernier siège entre : %s. L’égalité doit être tranchée conformément aux règlements administratifs.' ),
			'elec_none'      => array( 'en' => 'No candidate received any votes; no one is declared elected.', 'fr' => 'Aucune personne candidate n’a obtenu de voix; personne n’est déclaré élu.' ),
			'acclaimed_one'  => array( 'en' => 'The following candidate is declared ELECTED BY ACCLAMATION:', 'fr' => 'La personne candidate suivante est déclarée ÉLUE PAR ACCLAMATION :' ),
			'acclaimed_many' => array( 'en' => 'The following candidates are declared ELECTED BY ACCLAMATION:', 'fr' => 'Les personnes candidates suivantes sont déclarées ÉLUES PAR ACCLAMATION :' ),
			'seats_unfilled_one' => array( 'en' => '1 seat remains unfilled.', 'fr' => '1 siège demeure vacant.' ),
			'seats_unfilled' => array( 'en' => '%d seats remain unfilled.', 'fr' => '%d sièges demeurent vacants.' ),
			'position_unfilled' => array( 'en' => 'There were no candidates. The position remains UNFILLED.', 'fr' => 'Il n’y avait aucune candidature. Le poste demeure VACANT.' ),
			'positions_unfilled' => array( 'en' => 'There were no candidates. The %d positions remain UNFILLED.', 'fr' => 'Il n’y avait aucune candidature. Les %d postes demeurent VACANTS.' ),
			'question_win'   => array( 'en' => 'The option receiving the most votes is: %s.', 'fr' => 'L’option ayant obtenu le plus de voix est : %s.' ),
			'question_tie'   => array( 'en' => 'The vote is tied between: %s.', 'fr' => 'Le vote est à égalité entre : %s.' ),
			'provisional'    => array( 'en' => 'Result as declared on %s.', 'fr' => 'Résultat déclaré le %s.' ),
			// Email.
			'mail_csignin'   => array( 'en' => 'Use the private link below to sign in to the members\' area of: %s', 'fr' => 'Utilisez le lien privé ci-dessous pour accéder à l’espace des membres de : %s' ),
			'mail_subject'   => array( 'en' => 'Your voting link: %s', 'fr' => 'Votre lien de vote : %s' ),
			'mail_hello'     => array( 'en' => 'Hello %s,', 'fr' => 'Bonjour %s,' ),
			'mail_hello0'    => array( 'en' => 'Hello,', 'fr' => 'Bonjour,' ),
			'mail_use'       => array( 'en' => 'Use the private link below to verify your email and vote in: %s', 'fr' => 'Utilisez le lien privé ci-dessous pour confirmer votre courriel et voter à : %s' ),
			'mail_expires'   => array( 'en' => 'This link expires in %s hours. Do not forward it — anyone with this link can vote as you.', 'fr' => 'Ce lien expire dans %s heures. Ne le transférez pas : toute personne qui l’a en main peut voter à votre place.' ),
			'mail_ignore'    => array( 'en' => 'If you did not request this, you can ignore this email.', 'fr' => 'Si vous n’avez pas fait cette demande, vous pouvez ignorer ce courriel.' ),
		);
		return $s;
	}
}
