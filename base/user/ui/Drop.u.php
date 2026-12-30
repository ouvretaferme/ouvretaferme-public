<?php
namespace user;

/**
 * Handle user signup and profile edition
 */
class DropUi {

	/**
	 * La suppression du compte : ce qu'elle fait, puis le code envoyé par e-mail qui la confirme (`DropLib::requestClose()`).
	 * Pendant le délai, l'annulation, qui ne demande pas de code.
	 */
	public function close(User $eUser, MailCode $eMailCode): string {

		$eUser->expects(['email', 'deletedAt', 'cStructureOpen', 'hasApiAccess', 'cClientActive']);

		$h = '';

		if($eUser['deletedAt']) {

			$h .= \main\DesignUi::getCallout('danger', $this->getCloseMessage($eUser['deletedAt']));

			// Remis au planning pendant le délai, le compte en sortira à la clôture (`DropLib::closeExpired()`).
			if($eUser['cStructureOpen']->notEmpty()) {
				$h .= \main\DesignUi::getCallout('info', p("Ce jour-là, votre compte sera aussi retiré du planning de {list}.", "Ce jour-là, votre compte sera aussi retiré des plannings de {list}.", $eUser['cStructureOpen']->count(), ['list' => self::getNames($eUser['cStructureOpen'])]));
			}

			$h .= '<a data-ajax="/user/close:doCancel" class="btn btn-primary">'.s("Annuler la suppression de mon compte").'</a>';

			return $h;

		}

		$consequences = [
			['icon' => 'box-arrow-right', 'text' => s("<b>Votre compte</b> sera désactivé au bout de {value} jours, et vous ne pourrez plus vous y connecter.", UserSetting::CLOSE_TIMEOUT)],
			['icon' => 'trash', 'text' => s("<b>Votre nom, votre prénom, votre SIRET, vos coordonnées, votre mot de passe, votre photo et votre avatar</b> seront effacés au bout de {value} jours.", UserSetting::CLOSE_TIMEOUT)]
		];

		if($eUser['cStructureOpen']->notEmpty()) {
			$consequences[] = ['icon' => 'calendar-x', 'text' => p("Dès la confirmation, votre compte est retiré du planning de {list}, où votre temps de travail passé reste. Si vous annulez, il n'y revient pas.", "Dès la confirmation, votre compte est retiré des plannings de {list}, où votre temps de travail passé reste. Si vous annulez, il n'y revient pas.", $eUser['cStructureOpen']->count(), ['list' => self::getNames($eUser['cStructureOpen'])])];
		}

		if($eUser['hasApiAccess']) {
			$consequences[] = ['icon' => 'key', 'text' => s("Dès la confirmation, vos clés d'API et les accès des applications que vous avez autorisées sont révoqués, et le restent si vous annulez.")];
		}

		if($eUser['cClientActive']->notEmpty()) {
			$consequences[] = ['icon' => 'plug', 'text' => p("Votre application {list} sera désactivée au bout de {days} jours, pour toutes les structures qui l'utilisent.", "Vos applications {list} seront désactivées au bout de {days} jours, pour toutes les structures qui les utilisent.", $eUser['cClientActive']->count(), ['list' => self::getNames($eUser['cClientActive']), 'days' => UserSetting::CLOSE_TIMEOUT])];
		}

		$h .= \main\DesignUi::getWeigh(
			'danger',
			'person-x',
			s("Supprimer mon compte"),
			s("Vous disposez d'un délai de réflexion de {value} jours pour revenir sur votre décision.", UserSetting::CLOSE_TIMEOUT),
			$consequences,
			[s("Vous pouvez utiliser votre compte jusqu'à la fin du délai.")],
			TRUE
		);

		if($eMailCode->empty()) {
			$h .= $this->getSend($eUser);
		} else {
			$h .= $this->getForm($eUser);
		}

		return $h;

	}

	private function getSend(User $eUser): string {

		$h = '<p>'.s("Pour vérifier que c'est bien vous, un code à six chiffres sera envoyé à <b>{email}</b>. Il est valable dix minutes.", ['email' => encode($eUser['email'])]).'</p>';
		$h .= '<a data-ajax="/user/close:doSendCode" class="btn btn-danger">'.s("Recevoir le code").'</a>';

		return $h;

	}

	private function getForm(User $eUser): string {

		$form = new \util\FormUi();

		$h = '<p>'.s("Un code vient d'être envoyé à <b>{email}</b>. Il est valable dix minutes et ne sert qu'une fois.", ['email' => encode($eUser['email'])]).'</p>';

		$h .= $form->openAjax('/user/close:doClose');

			$h .= $form->group(
				s("Code reçu"),
				$form->text('code', NULL, [
					'inputmode' => 'numeric',
					'autocomplete' => 'one-time-code',
					'placeholder' => str_repeat('0', ChallengeLib::CODE_LENGTH),
					'autofocus' => TRUE
				])
			);

			$h .= $form->group(content:
				$form->submit(s("Supprimer mon compte"), ['class' => 'btn btn-danger']).
				' <a data-ajax="/user/close:doSendCode" class="btn btn-outline-primary">'.s("Recevoir un nouveau code").'</a>'
			);

		$h .= $form->close();

		return $h;

	}

	/**
	 * Le retrait du planning qu'une structure a refusé à la demande de suppression (`DropLib::requestClose()`).
	 */
	public function getClosePlanning(\Collection $cStructure): string {

		return p("Le retrait du planning de {list} a échoué. Votre compte n'est pas supprimé. Demandez un nouveau code pour réessayer.", "Le retrait des plannings de {list} a échoué. Votre compte n'est pas supprimé. Demandez un nouveau code pour réessayer.", $cStructure->count(), ['list' => self::getNames($cStructure)]);

	}

	/**
	 * « a », « a et b », « a, b et c ».
	 */
	protected static function getNames(\Collection $c): string {

		$names = $c->makeArray(fn(\Element $e) => '<b>'.encode($e['name']).'</b>');
		$last = array_pop($names);

		return ($names === []) ? $last : implode(', ', $names).' '.s("et").' '.$last;

	}

	/**
	 * Ce qui remplace le nom d'un compte fermé (`DropLib::closeNow()`).
	 */
	public static function getForgottenName(): string {
		return s("Compte supprimé");
	}

	/**
	 * Returns a message when a user has closed is account
	 */
	public function getCloseMessage($deletedAt): string {

		return s("Vous avez choisi de fermer votre compte. Il sera définitivement clôturé le {date} et vous ne pourrez plus vous y connecter. Vous pouvez continuer à l'utiliser avant cette date.", ['date' => \util\DateUi::numeric($deletedAt, \util\DateUi::DATE)]);

	}

	/**
	 * Le message qui porte le code de suppression : sujet, corps texte, corps HTML. Le code s'écrit en deux groupes de
	 * trois chiffres, comme celui de la connexion (`ChallengeUi::formatCode()`).
	 */
	public static function getCodeMail(User $eUser, string $code): array {

		$content = '<p>'.s("Bonjour,").'</p>';
		$content .= '<p>'.s("Vous avez demandé à supprimer votre compte. Saisissez ce code dans la fenêtre de suppression. Il est valable dix minutes et ne sert qu'une fois.").'</p>';

		return \main\MailSoftwareUi::format(
			s("Votre code pour supprimer votre compte"),
			$content,
			valueLabel: s("Votre code"),
			value: ChallengeUi::formatCode($code),
			asideTitle: s("Ce n'est pas vous ?"),
			asideText: s("Quelqu'un a accès à votre compte. Ignorez ce message, cette personne ne peut pas supprimer votre compte sans ce code, et changez votre mot de passe dès que possible."),
			brand: UserUi::getAccountBrand($eUser)
		);

	}

	public static function getCanceledMail(User $eUser): array {

		$brand = UserUi::getAccountBrand($eUser);

		$content = '<p>'.s("Bonjour,").'</p>';
		$content .= '<p>'.s("Vous avez annulé la suppression de votre compte. Il reste ouvert, et vous pouvez continuer à l'utiliser.").'</p>';

		return \main\MailSoftwareUi::format(
			s("Annulation de la suppression de votre compte"),
			$content,
			asideTitle: s("Ce n'est pas vous ?"),
			asideText: s("Quelqu'un a accès à votre compte. Changez votre mot de passe dès que possible."),
			brand: $brand
		);

	}

}
?>
