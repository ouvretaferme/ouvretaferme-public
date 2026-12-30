<?php
namespace amap;

class MembershipRequestUi {

	public static function urlPublic(\structure\Structure $eStructure): string {
		return '/amap/'.$eStructure['id'].'/adherer';
	}

	/** L'adresse que le bureau copie et diffuse, donc absolue et jamais relative. */
	public static function urlPublicAbsolute(\structure\Structure $eStructure): string {
		return \Lime::getUrl().self::urlPublic($eStructure);
	}

	/**
	 * Le geste de l'espace adhérent quand l'adhésion manque ou a pris fin : le formulaire d'adhésion, que
	 * l'appelant ne rend que s'il s'ouvre (`MembershipRequestLib::isOpen()`). La classe vient de l'appelant :
	 * un `btn` seul n'est visible que dans un bloc teinté.
	 */
	public static function getRequestLink(\structure\Structure $eStructure, Configuration $eConfiguration, string $class): string {
		return '<a href="'.self::urlPublic($eStructure).'" class="'.$class.'">'.self::getRequestLabel($eConfiguration).'</a>';
	}

	/** Le formulaire rouvert modifie la demande qui attend au lieu d'en déposer une autre (`MembershipRequestLib::fillAsk()`). */
	public static function getRequestLabel(Configuration $eConfiguration): string {
		return $eConfiguration['eMembershipRequestWaiting']->empty() ? s("Demander mon adhésion") : s("Modifier ma demande");
	}

	public static function urlList(\structure\Structure $eStructure, ?string $tab = NULL, bool $select = FALSE): string {

		$query = array_filter([
			'tab' => $tab,
			'select' => $select ? 1 : NULL
		], fn($value) => $value !== NULL);

		return '/ferme/'.$eStructure['id'].'/demandes'.($query === [] ? '' : '?'.http_build_query($query));

	}

	/** Le lien de l'e-mail de confirmation, absolu puisqu'il se lit hors du produit. */
	public static function urlConfirmAbsolute(MembershipRequest $e): string {
		return \Lime::getUrl().self::urlPublic($e['amap']).'/confirmer?token='.$e['token'];
	}

	public static function urlAccept(MembershipRequest $e, string $origin): string {
		return '/amap/membershipRequest:accept?id='.$e['id'].'&origin='.$origin;
	}

	public static function urlRefuse(MembershipRequest $e, string $origin): string {
		return '/amap/membershipRequest:refuse?id='.$e['id'].'&origin='.$origin;
	}

	/**
	 * L'en-tête de la page publique : qui est ce collectif, où et quand il distribue.
	 *
	 * Le foyer arrive ici par un lien qu'on lui a donné, sans avoir vu aucun autre écran du produit.
	 * Sans ces trois lignes, rien ne lui dit qu'il est au bon endroit.
	 */
	public function getPublicHeader(\structure\Structure $eStructure, Configuration $eConfiguration, \Collection $cPoint, int $producers): string {

		$h = '<div class="amap-request-banner">';

			$h .= '<div class="amap-request-banner-type">'.s("AMAP").'</div>';
			// Le titre de premier niveau de la page est le nom du collectif, comme sur `/amap/{id}`
			// (`ui/Home.u.php`) : c'est lui qui dit où le foyer est arrivé, et « Demande d'adhésion »
			// dit ce qu'il y fait.
			$h .= '<h1 class="amap-request-banner-name">'.encode($eStructure['name']).'</h1>';

			$lines = [];

			foreach($cPoint as $ePoint) {

				$name = encode($ePoint['name']);
				$slot = DistributionUi::getSlotLine($ePoint['slotStart'], $ePoint['slotEnd']);

				// Le jour et le créneau manquent l'un ou l'autre. Sans le jour, le point passe devant son
				// créneau : une ligne qui commence par « de 17:00 » se lit comme la fin d'une autre.
				if($ePoint['weekdaysHeld'] !== []) {
					$day = ucfirst(ConfigurationUi::getDays($ePoint['weekdaysHeld']));
					$lines[] = ($slot === NULL ? $day : $day.' '.$slot).', '.$name;
				} else {
					$lines[] = ($slot === NULL) ? $name : $name.', '.$slot;
				}

			}

			$lines[] = p("{value} producteur", "{value} producteurs", $producers);

			$h .= '<div class="amap-request-banner-line text-break">'.implode(' · ', $lines).'</div>';

		$h .= '</div>';

		return $h;

	}

	/**
	 * Le formulaire public, tel que le foyer le voit.
	 *
	 * Il n'expose aucun chiffre du collectif : ni la capacité, ni le nombre de foyers déjà inscrits,
	 * ni la file, ni un seul nom d'adhérent. Un compteur public serait le carnet du collectif offert
	 * à qui connaît son identifiant. Un collectif complet le dit en une phrase, sans nombre, et ne
	 * demande pas la cotisation : une place qu'on n'a pas ne se fait pas payer.
	 *
	 * Le tarif coché est celui que `MembershipRequestLib::create()` retiendra si le foyer n'en choisit
	 * pas d'autre.
	 *
	 * Rouvert sur la demande que le compte a déjà envoyée (`MembershipRequestLib::fillWaiting()`), le
	 * formulaire la modifie. L'adresse ne s'y change pas : c'est elle qui désigne la demande, et une
	 * autre adresse en ferait une seconde.
	 */
	public function getForm(\structure\Structure $eStructure, Configuration $eConfiguration, MembershipRequest $e): string {

		$form = new \util\FormUi();

		// Le titre est rendu ici et non par le gabarit, qui le poserait en second `<h1>` hors de la
		// colonne, au dessus du bandeau et donc avant ce qui situe le foyer. Il reste hors du nœud que
		// la réponse d'envoi remplace, sinon la page perdrait son titre en affichant la confirmation.
		//
		// Il ne nomme pas le collectif : la bannière le nomme une ligne plus haut. `$t->title`, lui,
		// le garde, parce que l'onglet, le favori et l'aperçu d'un lien partagé se lisent sans elle.
		//
		// Sans classe : aucune règle ne la dessinait, et une classe posée sans règle a l'air de gérer un
		// cas qu'elle ne gère pas.
		$h = '<h2>'.s("Demande d'adhésion").'</h2>';

		$h .= '<div id="amap-membership-request-form">';

			// Dans le nœud que la réponse d'envoi remplace : le texte s'adresse à qui va remplir, la
			// confirmation qui lui succède parle seule.
			if($eConfiguration['formWelcome'] !== NULL) {
				$h .= new \editor\EditorUi()->value($eConfiguration['formWelcome'], attributes: ['class' => 'mb-1']);
			}

			$waiting = $e['eMembershipRequestWaiting']->notEmpty();

			if($waiting) {

				$h .= '<div class="util-block-info">';

					$h .= '<p>'.self::getWaiting($e['eMembershipRequestWaiting']).'</p>';

					if($e['collectiveFull']) {
						$h .= '<p>'.s("L'AMAP est complète pour le moment.").'</p>';
					}

					$h .= '<p>'.s("Vous pouvez encore modifier votre demande.").'</p>';

				$h .= '</div>';

			} else if($e['collectiveFull']) {
				$h .= '<div class="util-block-info">'.s("L'AMAP est complète pour le moment. Le bureau vous répondra par e-mail quand une place sera libre.").'</div>';
			}

			$h .= $form->openAjax(self::urlPublic($eStructure).'/:doCreate');

				if($waiting) {
					$h .= $form->hidden('waiting', $e['eMembershipRequestWaiting']);
					$h .= $form->hidden('email', $e['email']);
					$h .= $form->dynamicGroups($e, ['firstName*', 'lastName*', 'phone*']);
				} else {
					$h .= $form->dynamicGroups($e, ['firstName*', 'lastName*', 'email*', 'phone*']);
				}

				$h .= $this->getFields($form, $eStructure, $eConfiguration, $e);

				if($e['cContractFull']->notEmpty()) {
					$h .= $form->dynamicGroup($e, 'contracts');
				}

				if($e['membershipAsked']) {
					$h .= $this->getMembership($form, $eConfiguration, $e);
				} else {
					$h .= $this->getMembershipKept($e);
				}

				$h .= $form->group(
					content: $form->submit($waiting ? s("Modifier ma demande") : s("Envoyer ma demande"), ['class' => 'btn btn-primary btn-lg'])
				);

			$h .= $form->close();

		$h .= '</div>';

		return $h;

	}

	/**
	 * Les champs facultatifs, ceux et seulement ceux que le collectif a ouverts.
	 *
	 * ⚠️ Les trois vivent dans la même propriété json, et chacun porte son propre `data-wrapper`, que
	 * nomment les étapes de `fields` (`MembershipRequest::properties()`) : `lime.js` pose un message sur
	 * **tous** les nœuds qui portent son wrapper, et le refus de la charte s'affichait aussi sous
	 * l'adresse et sous le nombre de personnes.
	 */
	public function getFields(\util\FormUi $form, \structure\Structure $eStructure, Configuration $eConfiguration, MembershipRequest $e): string {

		$h = '';

		foreach(array_intersect(MembershipRequest::FIELDS, $eConfiguration->getFormFieldsAsked()) as $field) {

			$value = $e->getField($field);

			$h .= match($field) {

				MembershipRequest::FIELD_ADDRESS => $form->group(
					s("Adresse postale"),
					$form->textarea('fields[address]', $value, ['rows' => 2]),
					['data-wrapper' => 'fields[address]']
				),

				MembershipRequest::FIELD_HOUSEHOLD => $form->group(
					s("Nombre de personnes du ménage"),
					$form->number('fields[household]', $value, ['min' => 1, 'max' => MembershipRequest::HOUSEHOLD_MAX, 'step' => 1, 'class' => 'form-control amap-request-number']),
					['data-wrapper' => 'fields[household]']
				),

				MembershipRequest::FIELD_CHARTER => $form->group(
					content: $form->checkbox('fields[charter]', '1', [
						'checked' => ($value === TRUE),
						'callbackLabel' => fn($input) => $input.'<span>'.s("J'ai lu la <link>charte de {value}</link>", ['value' => encode($eStructure['name']), 'link' => ConfigurationUi::getCharterLink($eStructure)]).'</span>'
					]),
					attributes: ['data-wrapper' => 'fields']
				)

			};

		}

		return $h;

	}

	/**
	 * La cotisation, ses tarifs et ses moyens de règlement. Un seul tarif ne se choisit pas : son
	 * montant est dit dans le titre, et le tarif posté sans être montré. Les moyens sont toujours des
	 * boutons radio, le premier coché : un moyen seul s'y lit coché, et le foyer sait ainsi comment il
	 * réglera. Plusieurs tarifs se choisissent en cartes, le premier coché, comme à la souscription
	 * (`MembershipUi::getPriceChoices()`). Une demande rouverte coche le tarif et le moyen déjà choisis,
	 * tant que l'AMAP les propose.
	 *
	 * Quand aucun tarif n'est payant, ni le moyen ni le moment du règlement ne se disent : il n'y a
	 * rien à régler.
	 *
	 * Rien ne se règle au formulaire : une vente créée ici obligerait à créer le client avant que le
	 * bureau n'ait tranché, et à la rembourser sur chaque refus.
	 */
	public function getMembership(\util\FormUi $form, Configuration $eConfiguration, MembershipRequest $e): string {

		$cMembershipPrice = $eConfiguration['cMembershipPrice'];
		$cMethod = $eConfiguration['cMethodAccepted'];

		$h = '';

		if($cMembershipPrice->count() === 1) {
			$h .= $form->hidden('price', $cMembershipPrice->first()['id']);
		}

		$h .= \main\DesignUi::getTitle('h3', self::getMembershipTitle($e), $cMembershipPrice->count() === 1 ? '<b class="font-lg">'.MembershipPriceUi::getAmount($cMembershipPrice->first()['amount']).'</b>' : '', 'mt-2');

		if($e['membershipRunningEndAt'] !== NULL) {
			$h .= \util\FormUi::info(s("Votre adhésion court déjà jusqu'au {value}.", \util\DateUi::numeric($e['membershipRunningEndAt'], \util\DateUi::DATE)));
		}

		// Le moment du règlement vaut pour toute la cotisation : il est dit une fois, sous son titre,
		// quels que soient les choix qui suivent.
		if($eConfiguration->hasMembershipPricePaid()) {

			$h .= '<div class="amap-membership-when">'.\util\FormUi::info(match($eConfiguration['membershipPaidOn']) {
				Configuration::ACCEPTED => s("Vous réglerez la cotisation une fois votre demande acceptée."),
				Configuration::DISTRIBUTION => s("Rien n'est à régler avant que le bureau accepte votre demande. Vous réglerez la cotisation à la première distribution.")
			}).'</div>';

		}

		if($cMembershipPrice->count() > 1) {

			$cMembershipPriceChosen = $cMembershipPrice->find(fn(MembershipPrice $eMembershipPrice) => $eMembershipPrice['name'] === $e['priceName']);
			$eMembershipPriceChecked = ($cMembershipPriceChosen->notEmpty() ? $cMembershipPriceChosen : $cMembershipPrice)->first();

			// Le champ s'appelle `price` et son erreur `priceName` : le groupe nomme son wrapper.
			$h .= $form->group(s("Tarif de la cotisation"), MembershipUi::getPriceChoices($form, $cMembershipPrice, $eMembershipPriceChecked), ['data-wrapper' => 'priceName']);

		}

		if($eConfiguration->asksMembershipMethod()) {

			$values = [];

			foreach($cMethod as $eMethod) {
				$values[$eMethod['id']] = \payment\MethodUi::getName($eMethod);
			}

			$chosen = ($e['method']->notEmpty() and $cMethod->offsetExists($e['method']['id']));

			// Deux colonnes et non trois : le champ est plus étroit que la ligne, et « Carte bancaire » y
			// passait à la ligne.
			$h .= $form->group(s("Moyen de règlement"), $form->radios('method', $values, $chosen ? $e['method']['id'] : $cMethod->first()['id'], ['required' => TRUE, 'columns' => 2]), ['class' => 'amap-membership-method']);

		}

		return $h;

	}

	/**
	 * Ce que la personne lit après son envoi, à la place du formulaire : la suite, dont le premier temps
	 * est la confirmation de son adresse, ou, quand son compte vérifié l'a prouvée et que la demande est
	 * déjà chez le bureau, ce qui reste à vivre une fois la demande arrivée (`getNextSteps()`).
	 *
	 * ⚠️ **Rien ne dépend de ce que le produit sait de l'adresse, hormis la preuve qu'en donne le compte
	 * connecté.** La page est la même qu'un compte existe ou non pour elle, qu'une demande y attende
	 * déjà ou non : un formulaire anonyme qui répondrait autrement dirait à qui tape des adresses
	 * lesquelles sont connues. Seul le titulaire de l'adresse, connecté à son compte vérifié, lit
	 * « transmise », ou « modifiée » quand sa demande attendait déjà : il n'apprend rien qu'il ne sache.
	 * Elle ne nomme que l'adresse que la personne vient de taper, et ne porte ni le jeton ni
	 * l'identifiant de la demande.
	 */
	public function getSent(\structure\Structure $eStructure, MembershipRequest $e): string {

		// Une seule racine, qui garde l'identifiant du formulaire : la réponse le remplace par
		// `outerHtml`, qui refuse un HTML à plusieurs racines (modèle : `DatePublicUi::getSent()`).
		$h = '<div id="amap-membership-request-form">';

		if($e['confirmedAt'] !== NULL) {

			if($e['eMembershipRequestWaiting']->notEmpty()) {
				$sent = s("Merci {value}, votre demande est modifiée.", encode($e['firstName']));
			} else {
				$sent = s("Merci {value}, votre demande est transmise au bureau.", encode($e['firstName']));
			}

			$h .= '<div class="util-block-success mb-2">'.$sent.'</div>';
			$h .= $this->getNextSteps($e);

			$h .= '</div>';

			return $h;

		}

			$h .= '<div class="util-block-success mb-2">'.s("Merci {value}, il reste à confirmer votre adresse e-mail.", encode($e['firstName'])).'</div>';

			$rows = '<div class="util-deck-row">';
				// Le bouton sous le texte et non à sa droite : à 360 px, il laisserait à la phrase la moitié
				// de la ligne, et l'adresse se couperait sur quatre lignes.
				$rows .= '<div class="util-deck-row-name">'.s("1. Vous confirmez votre adresse");
					$rows .= '<div class="util-annotation">'.s("Suivez le lien de l'e-mail envoyé à {value}. S'il n'arrive pas, regardez dans vos courriers indésirables.", '<b>'.encode($e['email']).'</b>').'</div>';
					$rows .= '<div class="mt-1">'.$this->getResend($eStructure).'</div>';
				$rows .= '</div>';
			$rows .= '</div>';

			foreach([
				s("2. Le bureau répond") => s("Par e-mail, qu'il accepte votre adhésion ou non."),
				s("3. Vous souscrivez") => s("Une fois votre adhésion acceptée, vous choisissez vos contrats parmi ceux que l'AMAP ouvre."),
			] as $step => $text) {
				$rows .= '<div class="util-deck-row"><div class="util-deck-row-name">'.$step.'<div class="util-annotation">'.$text.'</div></div></div>';
			}

			$h .= \main\DesignUi::getDeckFold($rows);

		$h .= '</div>';

		return $h;

	}

	/**
	 * Le renvoi du lien, grisé pendant le délai que le serveur fait respecter. La réponse du renvoi
	 * remplace ce bouton, que son `onrender` grise de nouveau.
	 */
	public function getResend(\structure\Structure $eStructure): string {

		return '<a id="amap-membership-request-resend" data-ajax="'.self::urlPublic($eStructure).'/:doResend" data-delay="'.MembershipRequest::RESEND_DELAY.'" onrender="AmapMembershipRequest.wait(this)" class="btn btn-outline-primary btn-sm">'.\Asset::icon('envelope').' '.s("Renvoyer l'e-mail").'</a>';

	}

	/**
	 * La page du lien de l'e-mail. Une demande vide est un lien qui ne vaut plus, inconnu ou expiré :
	 * la page ne sépare pas les deux, et propose de refaire la demande.
	 */
	public function getConfirmed(\structure\Structure $eStructure, MembershipRequest $e): string {

		// Le collectif est nommé par la carte au dessus, comme sur le formulaire.
		$h = '<h2>'.s("Demande d'adhésion").'</h2>';

		if($e->empty()) {

			$h .= '<div class="util-block-info">';
				$h .= '<p>'.s("Ce lien ne vaut plus. Une demande non confirmée ne dure que quelques jours.").'</p>';
				$h .= '<a href="'.self::urlPublic($eStructure).'" class="btn btn-primary">'.s("Refaire ma demande").'</a>';
			$h .= '</div>';

			return $h;

		}

		if($e['status'] === MembershipRequest::ACCEPTED) {

			$h .= '<div class="util-block-success mb-2">'.s("Le bureau a accepté votre demande d'adhésion, {value}.", encode($e['firstName'])).'</div>';

			if($e['hasAccount']) {
				$h .= '<a href="'.HomeUi::urlEnter($eStructure).'" class="btn btn-primary">'.s("Entrer dans l'AMAP").'</a>';
			} else {
				$h .= '<p>'.s("Créez votre compte depuis l'invitation reçue à {value} pour entrer dans l'AMAP.", '<b>'.encode($e['email']).'</b>').'</p>';
			}

			return $h;

		}

		if($e['status'] === MembershipRequest::REFUSED) {

			$h .= '<div class="util-block-info">'.s("Le bureau n'a pas retenu votre demande d'adhésion.").'</div>';

			return $h;

		}

		$h .= '<div class="util-block-success mb-2">'.s("Votre adresse e-mail est confirmée, merci {value}. Le bureau a reçu votre demande.", encode($e['firstName'])).'</div>';
		$h .= $this->getNextSteps($e);

		return $h;

	}

	/**
	 * Ce qui reste à vivre une fois la demande chez le bureau, qu'elle y soit arrivée par le lien ou par le compte.
	 *
	 * Une AMAP complète ajoute l'attente d'une place en tête, sans nombre, ni capacité ni rang : le
	 * bureau accepte dans l'ordre qu'il veut, et la page ne se relit pas quand une place se libère.
	 */
	private function getNextSteps(MembershipRequest $e): string {

		$answer = s("Par e-mail à {value}, qu'il accepte votre adhésion ou non.", '<b>'.encode($e['email']).'</b>');
		$subscribe = s("Une fois votre adhésion acceptée, vous choisissez vos contrats parmi ceux que l'AMAP ouvre.");

		if($e['collectiveFull']) {
			$steps = [
				s("1. Vous attendez une place") => s("L'AMAP est complète pour le moment."),
				s("2. Le bureau répond") => $answer,
				s("3. Vous souscrivez") => $subscribe,
			];
		} else {
			$steps = [
				s("1. Le bureau répond") => $answer,
				s("2. Vous souscrivez") => $subscribe,
			];
		}

		$rows = '';

		foreach($steps as $step => $text) {
			$rows .= '<div class="util-deck-row"><div class="util-deck-row-name">'.$step.'<div class="util-annotation">'.$text.'</div></div></div>';
		}

		return \main\DesignUi::getDeckFold($rows);

	}

	/**
	 * L'entrée ouverte par un compte qui n'a pas de fiche ici : elle dit où en est ce compte, une demande
	 * qui attend le bureau, sinon l'adhésion si l'AMAP prend les demandes en ligne. Le compte accepté
	 * sous une autre adresse garde son chemin dans les trois cas : changer de compte déconnecte, puis la
	 * connexion ramène sur l'entrée. L'adresse attendue ne s'y lit pas : l'e-mail d'acceptation la nomme
	 * déjà à qui l'a reçu.
	 */
	public function getEnter(\structure\Structure $eStructure, MembershipRequest $eMembershipRequestWaiting, MembershipRequest $eMembershipRequestRefused, bool $formOpen): string {

		$h = '<h2>'.s("Entrer dans l'AMAP").'</h2>';

		if($eMembershipRequestWaiting->notEmpty()) {

			$h .= '<div class="util-block-info">';
				$h .= '<p>'.self::getWaiting($eMembershipRequestWaiting).'</p>';
			$h .= '</div>';

		} else if($eMembershipRequestRefused->notEmpty()) {

			$h .= '<div class="util-block-info">';
				$h .= '<p>'.self::getRefusedAnswer($eMembershipRequestRefused).'</p>';
				$h .= self::getRefusedMessage($eMembershipRequestRefused);
			$h .= '</div>';

			if($formOpen) {
				$h .= '<p><a href="'.self::urlPublic($eStructure).'" class="btn btn-primary btn-lg">'.s("Demander à adhérer").'</a></p>';
			}

		} else if($formOpen) {

			$h .= '<p>'.s("Vous n'êtes pas encore adhérent de cette AMAP. Le bureau accepte chaque demande d'adhésion avant que vous puissiez souscrire aux contrats.").'</p>';
			$h .= '<p><a href="'.self::urlPublic($eStructure).'" class="btn btn-primary btn-lg">'.s("Demander à adhérer").'</a></p>';

		} else {

			$h .= '<div class="util-block-info">';
				$h .= '<p>'.s("Vous n'êtes pas adhérent de cette AMAP, et elle ne prend pas de demande d'adhésion en ligne. Contactez son bureau pour la rejoindre.").'</p>';
			$h .= '</div>';

		}

		$h .= '<p class="util-annotation">'.s("Le bureau vous a déjà accepté sous une autre adresse e-mail ? <link>Changer de compte</link>", [
			'link' => '<a data-ajax="/user/log:out" post-redirect="'.encode(\Lime::getHostUrl().HomeUi::urlEnter($eStructure)).'">'
		]).'</p>';

		return $h;

	}

	/** La demande que le bureau n'a pas tranchée, dite de même à l'entrée de l'AMAP, au formulaire rouvert et à l'ancien adhérent. */
	public static function getWaiting(MembershipRequest $eMembershipRequestWaiting): string {

		return s("Le bureau n'a pas encore répondu à votre demande d'adhésion du {date}. Il vous répondra par e-mail à {email}, qu'il accepte votre adhésion ou non.", [
			'date' => \util\DateUi::numeric($eMembershipRequestWaiting['createdAt'], \util\DateUi::DATE),
			'email' => '<b>'.encode($eMembershipRequestWaiting['email']).'</b>'
		]);

	}

	/** Le titre est le nom du menu Adhérents, dont les demandes sont une page : la page ouverte se lit dans les onglets de tête. */
	public function getTitle(\structure\Structure $eStructure, int $level = 1, bool $help = FALSE): string {

		return \main\DesignUi::getPageHeader(
			s("Adhérents"),
			tools: '<a href="'.self::urlPublic($eStructure).'" target="_blank" class="btn btn-outline-secondary">'.\Asset::icon('box-arrow-up-right').'<span> '.s("Le formulaire public").'</span></a>'.HelpUi::getButton('requests', $help),
			level: $level
		);

	}

	/**
	 * Une option du filtre est un état : aucune colonne ne le redit sur chaque ligne. La dernière porte ce qui
	 * reste à faire de la demande, les gestes en attente et la fiche une fois acceptée, et sur les
	 * refusées, qui n'ont plus de geste, la date du refus. La cotisation n'a sa colonne que lorsque
	 * l'AMAP la demande (`$membership`). `$ranked` marque chaque demande de sa place dans l'ordre
	 * d'arrivée (`getHousehold()`).
	 */
	public function getList(\structure\Structure $eStructure, Configuration $eConfiguration, \Collection $cMembershipRequest, array $counts, int $households, string $tab, bool $membership, bool $ranked, bool $select = FALSE): string {

		\Asset::css('amap', 'membershipRequest.css');

		if(array_sum($counts) === 0) {
			return $this->getEmpty($eStructure);
		}

		// Les cases de la sélection, sous l'onglet des demandes en attente, le seul où une demande se
		// tranche (`$select`, `page/membershipRequest.p.php`).
		$batches = [];

		if($tab === MembershipRequest::WAITING) {
			foreach($cMembershipRequest as $eMembershipRequest) {
				$batches[$eMembershipRequest['id']] = self::getBatchAccepted($eMembershipRequest, $eConfiguration);
			}
		}

		$selectable = array_filter($batches) !== [];

		// « Terminé » reste offert en sélection quand plus aucune demande n'a de case, pour en sortir.
		$tools = ($select or $selectable) ?
			'<a href="'.self::urlList($eStructure, select: $select === FALSE).'" class="btn btn-outline-primary">'.\Asset::icon('check2-square').' '.($select ? s("Terminé") : s("Sélectionner")).'</a>' :
			'';

		// La capacité et les demandes en attente décrivent le collectif et non l'état retenu : elles
		// ouvrent l'écran, sous le filtre que la vue pose en tête de l'écran (`getFilters()`).
		$h = $this->getCapacity($eConfiguration, $households, $counts[MembershipRequest::WAITING], $tools);

		if($cMembershipRequest->empty()) {
			return $h.'<div class="util-empty">'.self::getEmptyStatus($tab).'</div>';
		}

		$refused = ($tab === MembershipRequest::REFUSED);
		$select = ($select and $selectable);

		$class = 'util-table util-table-even amap-requests util-table-stack util-table-stack-compact util-list-cards'.($membership ? ' amap-requests-membership' : '');

		$h .= $select ?
			'<div class="'.$class.' amap-requests-batch" data-batch="#batch-amap-membership-request">' :
			'<div class="'.$class.'">';

			$h .= '<div class="util-table-head">';
				if($select) {
					$h .= '<div>';
						$h .= \main\DesignUi::getCheckbox('label', new \util\FormUi()->inputCheckbox(NULL, '1', [
							'id' => 'amap-requests-batch-all',
							'class' => 'batch-all',
							'oninput' => 'AmapMembershipRequest.toggleSelection(this)'
						]));
						// Le libellé n'a pas de jumeau : au téléphone, la tête ne garde que la case (`util-table-stack-compact`),
						// et le CSS ne sait pas écrire un texte que le balisage ne porte pas. Il se pose à côté de la zone
						// de la case, comme dans `CustomerUi::getList()`.
						$h .= '<label for="amap-requests-batch-all" class="hide-md-up">'.s("Tout sélectionner").'</label>';
					$h .= '</div>';
				}
				$h .= '<div>'.s("Nom").'</div>';
				$h .= '<div>'.s("Contact").'</div>';
				$h .= '<div>'.s("Reçue le").'</div>';
				if($membership) {
					$h .= '<div class="text-end">'.s("Cotisation").'</div>';
				}
				$h .= '<div>'.($refused ? s("Refusée le") : '').'</div>';
			$h .= '</div>';

			$rank = 0;

			foreach($cMembershipRequest as $eMembershipRequest) {

				$rank++;

				$h .= '<div class="util-table-row">';
					if($select) {
						// La cellule se pose même sans case : au bureau, la grille place les cellules dans l'ordre,
						// et le nom glisserait sinon dans la piste des cases.
						$h .= '<div>';
							if($batches[$eMembershipRequest['id']] !== []) {
								$h .= \main\DesignUi::getCheckbox('label', self::getBatchCheckbox($eMembershipRequest, $batches[$eMembershipRequest['id']]));
							}
						$h .= '</div>';
					}
					$h .= '<div>'.$this->getHousehold($eMembershipRequest, $ranked ? $rank : NULL).'</div>';
					$h .= '<div>'.$this->getContact($eMembershipRequest).'</div>';
					// Seule date de la carte, elle se lit sans son nom ; une demande refusée en a deux.
					$h .= '<div'.($refused ? ' data-label="'.s("Reçue le").'"' : '').'>'.$this->getReceived($eMembershipRequest).'</div>';
					if($membership) {
						$h .= '<div class="text-end" data-label="'.s("Cotisation").'">'.$this->getAmountValue($eMembershipRequest, $eConfiguration).'</div>';
					}

					if($refused) {
						$h .= '<div data-label="'.s("Refusée le").'">'.$this->getRefused($eMembershipRequest).'</div>';
					} else {
						$h .= '<div class="text-end util-table-stack-action">'.$this->getActions($eMembershipRequest).'</div>';
					}

				$h .= '</div>';

			}

		$h .= '</div>';

		if($select) {
			\Asset::js('amap', 'membershipRequest.js');
			$h .= $this->getBatch();
		}

		return $h;

	}

	/**
	 * Toute demande en attente que le bureau peut refuser se refuse en lot. L'acceptation en lot ne
	 * prend que celles dont le tarif est connu : un tarif à choisir se choisit sur la ligne, dans le
	 * panneau d'une seule demande.
	 */
	protected static function getBatchAccepted(MembershipRequest $e, Configuration $eConfiguration): array {

		$batch = [];

		if($e->assertAccept() and $e->isPriceChosenOnAccept($eConfiguration) === FALSE) {
			$batch[] = 'accept-accept';
		}

		if($e->assertRefuse()) {
			$batch[] = 'accept-refuse';
		}

		return $batch;

	}

	protected static function getBatchCheckbox(MembershipRequest $e, array $batch): string {

		return new \util\FormUi()->inputCheckbox('batch[]', $e['id'], [
			'oninput' => 'AmapMembershipRequest.changeSelection()',
			'data-batch' => implode(' ', $batch)
		]);

	}

	/** « Refuser » en zone de danger, comme « Annuler » aux distributions (`DistributionUi::getBatch()`). */
	public function getBatch(): string {

		$count = fn(string $test) => ' '.\main\DesignUi::getCounter('', 'solid', class: 'batch-item-count', attributes: ['data-batch-test' => $test, 'data-batch-contains' => 'count', 'data-batch-only' => 'hide']);

		$menu = '<a data-ajax="/amap/membershipRequest:acceptCollection" data-ajax-method="get" data-batch-test="accept-accept" data-batch-contains="get" data-batch-not-contains="hide" class="batch-item">';
			$menu .= \Asset::icon('person-check');
			$menu .= '<span>'.s("Accepter").$count('accept-accept').'</span>';
		$menu .= '</a>';

		$danger = '<a data-ajax="/amap/membershipRequest:refuseCollection" data-ajax-method="get" data-batch-test="accept-refuse" data-batch-contains="get" data-batch-not-contains="hide" class="batch-item">';
			$danger .= \Asset::icon('person-x');
			$danger .= '<span>'.s("Refuser").$count('accept-refuse').'</span>';
		$danger .= '</a>';

		return \util\BatchUi::group('batch-amap-membership-request', $menu, $danger, title: s("Pour les demandes sélectionnées"), hide: 'AmapMembershipRequest.hideSelection()');

	}

	/**
	 * Les trois états et leurs comptes, forme de `CustomerUi::getFilters()` et de `ProducerUi::getFilters()`,
	 * les deux écrans voisins du même menu qui bornent une liste par un statut.
	 *
	 * ⚠️ Écart assumé avec ces deux-là, qui effacent le filtre quand le second compte est nul : les
	 * trois options restent rendues même à zéro, « En attente 0 » étant ce que le bureau vient
	 * chercher.
	 *
	 * C'est pourquoi le `h1` ne porte aucun compteur, là où la liste des adhérents en garde un pour
	 * le cas sans filtre : ici ce cas n'existe pas, et le nombre des demandes en attente serait
	 * écrit deux fois à moins de cent pixels d'écart.
	 *
	 * Rend le filtre, que la vue pose en tête de l'écran (`mainFilter`), et la chaîne vide tant que
	 * l'AMAP n'a reçu aucune demande, l'écran disant alors comment en recevoir (`getList()`).
	 */
	public function getFilters(\structure\Structure $eStructure, array $counts, string $tab): string {

		if(array_sum($counts) === 0) {
			return '';
		}

		$labels = self::getStatusLabels();

		$h = '';

		foreach($counts as $value => $count) {
			$h .= \main\DesignUi::getFilterOption($labels[$value], ['href' => self::urlList($eStructure, $value)], $tab === $value, (string)$count);
		}

		return \main\DesignUi::getFilterOptions($h);

	}

	/** Le libellé de l'état vide le nomme : « dans cet état » obligerait à remonter lire lequel. */
	protected static function getEmptyStatus(string $tab): string {

		return match($tab) {
			MembershipRequest::WAITING => s("Aucune demande en attente."),
			MembershipRequest::ACCEPTED => s("Aucune demande acceptée."),
			MembershipRequest::REFUSED => s("Aucune demande refusée.")
		};

	}

	/**
	 * La phrase de capacité, une seule, et c'est le verbe qui dit l'état.
	 *
	 * Complet est un état, pas une alerte : rien n'est bloqué, une demande reste légitime sur un
	 * collectif plein, et le bureau accepte au delà s'il le veut. Le fond ne le distingue donc pas,
	 * sans quoi la couleur serait la seule chose à le dire et le lecteur comparerait deux nombres.
	 *
	 * Sans capacité déclarée, rien ne se dit : une phrase qui annoncerait « aucune limite » serait du
	 * bruit sur tous les collectifs qui n'en ont jamais posé.
	 *
	 * Les demandes en attente se rapportent aux places libres, ou, sur un collectif plein, à leur
	 * ordre d'arrivée, que le bureau lit pour choisir qui entre quand une place est libre.
	 *
	 * `mb-2` parce que la phrase décrit le collectif et non l'état retenu : sans elle, la marge du
	 * paragraphe la laisse deux fois plus près du filtre que du titre, et elle se lit comme sa
	 * légende.
	 */
	protected function getCapacity(Configuration $eConfiguration, int $households, int $waiting, string $tools = ''): string {

		if($eConfiguration['formCapacity'] === NULL) {
			return ($tools === '') ? '' : '<div class="text-end mb-2">'.$tools.'</div>';
		}

		$values = [
			'households' => '<b>'.p("{value} adhérent", "{value} adhérents", $households).'</b>',
			'places' => p("{value} place", "{value} places", $eConfiguration['formCapacity'])
		];

		if($eConfiguration->isCollectiveOverCapacity($households)) {
			$text = s("L'AMAP dépasse sa capacité, {households} pour {places}.", $values);
		} else if($eConfiguration->isCollectiveFull($households)) {
			$text = s("L'AMAP est complète, {households} pour {places}.", $values);
		} else {
			$text = s("L'AMAP compte {households} pour {places}.", $values);
		}

		if($waiting > 0) {

			$requests = '<b>'.p("{value} demande", "{value} demandes", $waiting).'</b>';

			if($eConfiguration->isCollectiveFull($households)) {
				$text .= ' '.p("{requests} en attente d'une place.", "{requests} en attente d'une place, dans leur ordre d'arrivée.", $waiting, ['requests' => $requests]);
			} else {
				$text .= ' '.p("{requests} en attente de réponse, pour {places}.", "{requests} en attente de réponse, pour {places}.", $waiting, [
					'requests' => $requests,
					'places' => p("{value} place libre", "{value} places libres", $eConfiguration['formCapacity'] - $households)
				]);
			}

		}

		if($tools === '') {
			return '<p class="color-muted mb-2">'.$text.'</p>';
		}

		// La phrase à gauche, « Sélectionner » à droite, comme le calendrier des distributions
		// (`DistributionUi::getCalendarTitle()`).
		$h = \main\DesignUi::getTitle(NULL, '<p class="color-muted">'.$text.'</p>', '<div>'.$tools.'</div>');

		return $h;

	}

	/**
	 * Le foyer, et sur un collectif plein sa place dans l'ordre d'arrivée (`$rank`), que le bureau lit
	 * sans compter les lignes pour choisir qui entre quand une place est libre. Le choix reste le
	 * sien, il peut accepter toute demande en attente (`MembershipRequest::acceptAccept()`). Sous des places
	 * libres, aucun rang : chaque demande peut entrer, et un numéro ferait croire à un classement.
	 * Le rang qualifie la demande et ne compte rien : il se pose en badge, et non en `util-counter`.
	 */
	protected function getHousehold(MembershipRequest $e, ?int $rank): string {

		$h = '<b>'.encode($e['firstName'].' '.$e['lastName']).'</b>';

		if($rank !== NULL) {
			$h .= ' <span class="badge badge-outline">'.p("{value}<sup>re</sup> arrivée", "{value}<sup>e</sup> arrivée", $rank).'</span>';
		}

		$details = [];

		if($e->getField(MembershipRequest::FIELD_HOUSEHOLD) !== NULL) {
			$details[] = p("{value} personne", "{value} personnes", $e->getField(MembershipRequest::FIELD_HOUSEHOLD));
		}

		if($e->getField(MembershipRequest::FIELD_CHARTER) === TRUE) {
			$details[] = \Asset::icon('check-lg').' '.s("Charte acceptée");
		}

		if($details !== []) {
			$h .= '<div class="util-annotation">'.implode(' · ', $details).'</div>';
		}

		if($e->getField(MembershipRequest::FIELD_ADDRESS) !== NULL) {
			$h .= '<div class="util-annotation">'.\util\TextUi::multiline($e->getField(MembershipRequest::FIELD_ADDRESS)).'</div>';
		}

		// Une demande tranchée ne dit plus d'où venait la personne : l'acceptation a changé l'état de sa fiche.
		if(
			$e['status'] === MembershipRequest::WAITING and
			$e['customer']->notEmpty()
		) {
			$h .= '<div class="font-sm">'.\Asset::icon('person').' <a href="'.CustomerUi::url($e['customer']).'">'.($e['customer']['status'] === \selling\Customer::ACTIVE ? s("Déjà dans l'AMAP") : s("Ancien adhérent")).'</a></div>';
		}

		$h .= self::getHouseholdLines(
			self::getHouseholdNames($e['cMembershipRequestHousehold']),
			self::getHouseholdNames($e['cMembershipRequestSameName']),
			self::getHouseholdNames($e['cMembershipRequestSameAddress'])
		);

		if($e['cContract']->notEmpty()) {
			$h .= '<div class="util-annotation">'.\Asset::icon('hourglass-split').' '.s("Liste d'attente demandée pour {contracts}", ['contracts' => self::getContractNames($e['cContract'])]).'</div>';
		}

		foreach($e['cSubscriptionInvitation'] as $eSubscriptionInvitation) {
			$h .= '<div class="util-annotation">'.\Asset::icon('people').' '.s("Invitation de {holder} à partager le contrat {contract}", [
				'holder' => encode($eSubscriptionInvitation['subscription']['customer']->getName()),
				'contract' => '<b>'.encode($eSubscriptionInvitation['subscription']['contract']['name']).'</b>'
			]).'</div>';
		}

		return $h;

	}

	/** L'e-mail, le téléphone dessous. */
	protected function getContact(MembershipRequest $e): string {

		return encode($e['email']).'<div class="util-annotation">'.encode($e['phone']).'</div>';

	}

	/**
	 * Les noms des autres demandes du même foyer probable (`MembershipRequestLib::fillHouseholds()`).
	 *
	 * @return string[]
	 */
	protected static function getHouseholdNames(\Collection $cMembershipRequest): array {

		return $cMembershipRequest->makeArray(fn(MembershipRequest $eMembershipRequest) => self::getHouseholdName(
			$eMembershipRequest['firstName'].' '.$eMembershipRequest['lastName'],
			($eMembershipRequest['status'] === MembershipRequest::ACCEPTED) ? $eMembershipRequest['customer']['id'] : NULL,
			($eMembershipRequest['status'] === MembershipRequest::ACCEPTED and $eMembershipRequest['customer']['status'] === \selling\Customer::ACTIVE)
		));

	}

	/**
	 * Une demande acceptée mène à la fiche de son adhérent, qui dit déjà ce qu'il a réglé. Une fiche
	 * sortie de l'AMAP depuis l'acceptation y mène encore, sous le mot de son badge (`CustomerUi`).
	 */
	public static function getHouseholdName(string $name, ?int $customer, bool $active): string {

		if($customer === NULL) {
			return encode($name);
		}

		$link = '<a href="'.CustomerUi::url(new \selling\Customer(['id' => $customer])).'">'.encode($name).'</a>';

		return $active ?
			s("{name}, déjà dans l'AMAP", ['name' => $link]) :
			s("{name}, ancien adhérent", ['name' => $link]);

	}

	/**
	 * Le rapprochement des demandes d'un même foyer, une ligne par façon de se ressembler, sous le nom
	 * du foyer : dans la liste des demandes et sur le tableau de bord du bureau. Les noms arrivent
	 * prêts à écrire.
	 *
	 * @param string[] $household Même nom et même adresse.
	 * @param string[] $sameName
	 * @param string[] $sameAddress
	 */
	public static function getHouseholdLines(array $household, array $sameName, array $sameAddress): string {

		$lines = [];

		if($household !== []) {
			$lines[] = s("Même nom et même adresse que {names}", ['names' => SubscriptionPaymentUi::getList($household)]);
		}

		if($sameName !== []) {
			$lines[] = s("Même nom que {names}", ['names' => SubscriptionPaymentUi::getList($sameName)]);
		}

		if($sameAddress !== []) {
			$lines[] = s("Même adresse que {names}", ['names' => SubscriptionPaymentUi::getList($sameAddress)]);
		}

		$h = '';

		foreach($lines as $line) {
			$h .= '<div class="font-sm">'.\Asset::icon('house-door').' '.$line.'</div>';
		}

		return $h;

	}

	/**
	 * La date, et l'ancienneté dessous : c'est elle que le bureau lit. Passé le jour même, elle compte les
	 * jours du calendrier, et non les heures écoulées, que `DateUi::ago()` arrondit au-delà de la date écrite
	 * au-dessus.
	 */
	protected function getReceived(MembershipRequest $e): string {

		$days = $e->getReceivedDays();

		$ago = ($days === 0) ? mb_strtolower(\util\DateUi::ago($e['createdAt'])) : p("il y a {value} jour", "il y a {value} jours", $days);

		$h = \util\DateUi::numeric($e['createdAt'], \util\DateUi::DATE);
		$h .= '<div class="util-annotation">'.$ago.'</div>';

		return $h;

	}

	/**
	 * Le montant, et dessous le tarif et le moyen que le foyer a choisis. Une demande qui a repris
	 * l'adhésion en cours n'a rien fait encaisser, et une demande en attente que son acceptation
	 * couvrira ne fera rien encaisser : ce qu'elles proposaient ne se montre plus.
	 *
	 * Un montant nul porte deux sens que seule la configuration sépare : le collectif ne demande
	 * rien, ou la file était pleine quand la demande est arrivée. Sans tarif déclaré par le
	 * collectif, la cellule ne rend rien plutôt qu'une phrase fausse. Avec un tarif, une demande en
	 * attente laisse au bureau le choix du tarif à l'acceptation (`isPriceChosenOnAccept()`).
	 */
	protected function getAmountValue(MembershipRequest $e, Configuration $eConfiguration): string {

		if(
			$e['membershipReused'] or
			($e['status'] === MembershipRequest::WAITING and $e->isMembershipCovered())
		) {
			return '<span class="color-muted">'.s("aucune").'</span>';
		}

		if($e['amount'] !== NULL) {
			return MembershipPriceUi::getAmount($e['amount']).self::getChoice($e['priceName'], $e['method']);
		}

		if($eConfiguration->hasMembershipPrice() === FALSE) {
			return '';
		}

		if($e['status'] === MembershipRequest::WAITING and $e->isPriceChosenOnAccept($eConfiguration)) {
			return s("Tarif à choisir").'<div class="util-annotation">'.s("à régler à l'entrée").'</div>';
		}

		return '<span class="color-muted">'.s("à régler à l'entrée").'</span>';

	}

	/** Le tarif et le moyen choisis, tels que les demandes et les adhésions les montrent sous un montant. */
	public static function getChoice(?string $priceName, \payment\Method $eMethod): string {

		$choices = [];

		if($priceName !== NULL) {
			$choices[] = encode($priceName);
		}

		if($eMethod->notEmpty()) {
			$choices[] = \payment\MethodUi::getName($eMethod);
		}

		if($choices === []) {
			return '';
		}

		return '<div class="util-annotation">'.implode(' · ', $choices).'</div>';

	}

	/** `MembershipRequestLib::refuse()` pose la date avec le statut : une demande refusée la porte toujours. */
	protected function getRefused(MembershipRequest $e): string {

		$h = \util\DateUi::numeric($e['refusedAt'], \util\DateUi::DATE);

		if($e['refusedReason'] !== NULL) {
			$h .= '<div class="util-annotation">'.\util\TextUi::multiline($e['refusedReason']).'</div>';
		}

		return $h;

	}

	/** Ce que lit la personne dont la demande est refusée. */
	public static function getRefusedAnswer(MembershipRequest $e): string {
		return s("Le bureau a refusé votre demande d'adhésion le {value}.", \util\DateUi::numeric($e['refusedAt'], \util\DateUi::DATE));
	}

	public static function getRefusedMessage(MembershipRequest $e): string {

		if($e['refusedReason'] === NULL) {
			return '';
		}

		$h = '<dl class="util-presentation util-presentation-1">';
			$h .= '<dt>'.s("Message du bureau").'</dt>';
			$h .= '<dd>'.\util\TextUi::multiline($e['refusedReason']).'</dd>';
		$h .= '</dl>';

		return $h;

	}

	/**
	 * Chaque geste est posé sous son propre prédicat, et non les deux sous celui de l'acceptation.
	 *
	 * Le module déclare deux couples distincts (`canAccept`/`acceptAccept`, `canRefuse`/`acceptRefuse`),
	 * et la page valide bien `doRefuse` avec le second : les deux prédicats se valent aujourd'hui, mais
	 * ce qui les fera diverger est la seule raison d'en avoir écrit deux.
	 */
	protected function getActions(MembershipRequest $e): string {

		$actions = [];

		if($e->assertAccept()) {
			$actions[] = '<a data-ajax="'.self::urlAccept($e, 'list').'" data-ajax-method="get" class="btn btn-outline-primary btn-sm">'.s("Accepter").'</a>';
		}

		if($e->assertRefuse()) {
			$actions[] = '<a data-ajax="'.self::urlRefuse($e, 'list').'" data-ajax-method="get" class="btn btn-outline-primary btn-sm">'.s("Refuser").'</a>';
		}

		// L'acceptation écrit le client de la demande (`MembershipRequestLib::accept()`) : une demande
		// acceptée a toujours un adhérent à montrer.
		if($e['status'] === MembershipRequest::ACCEPTED) {
			$actions[] = '<a href="'.CustomerUi::url($e['customer']).'" class="btn btn-outline-primary btn-sm">'.s("Voir la fiche").'</a>';
		}

		return implode(' ', $actions);

	}

	public function getEmpty(\structure\Structure $eStructure): string {

		return \main\DesignUi::getBlockEmpty(
			s("Aucune demande d'adhésion"),
			s("Partagez l'adresse du formulaire d'adhésion pour recevoir des demandes."),
			self::getCopyUrl($eStructure, 'btn btn-primary')
		);

	}

	/**
	 * Le bouton qui copie l'adresse du formulaire, avec son porteur. L'adresse ne s'affiche pas : posée
	 * dans une phrase centrée et plafonnée à 44 caractères, elle se coupait en deux morceaux à toutes
	 * les largeurs. `doCopy()` lit le `textContent` du porteur, qui n'a donc pas besoin d'être rendu.
	 */
	public static function getCopyUrl(\structure\Structure $eStructure, string $class): string {

		$h = '<a href="'.self::urlPublic($eStructure).'" id="amap-request-url" class="hide">'.encode(self::urlPublicAbsolute($eStructure)).'</a>';
		$h .= \util\TextUi::copy('#amap-request-url', s("Adresse copiée"), s("Copier l'adresse du formulaire"), $class);

		return $h;

	}

	/**
	 * Sous les distributions d'un producteur hors du bureau : ses clients demandent leur adhésion par
	 * le formulaire, dont il copie l'adresse ou qu'il leur écrit par une campagne de sa structure
	 * (`$campaign`, le droit d'écrire à ses clients). Rien ne passe de sa structure à l'AMAP. Formulaire
	 * fermé, il lit pourquoi il n'a rien à envoyer.
	 */
	public static function getProducerInvite(\structure\Structure $eStructure, Producer $eProducer, bool $open, bool $campaign): string {

		$h = '<h4 class="mt-2">'.s("Inviter vos clients à adhérer").'</h4>';

		if($open === FALSE) {
			return $h.'<p>'.s("Le bureau de l'AMAP n'a pas ouvert son formulaire d'adhésion.").'</p>';
		}

		$h .= '<p>'.s("Ils remplissent le formulaire de l'AMAP, et le bureau répond à chaque demande.").'</p>';
		$h .= '<div class="util-buttons">';
			$h .= self::getCopyUrl($eProducer['amap'], 'btn btn-outline-primary');
			if($campaign) {
				$h .= '<a href="/selling/campaign:createSelect?id='.$eStructure['id'].'&amap='.$eProducer['id'].'" class="btn btn-outline-primary">'.\Asset::icon('envelope').' '.s("Écrire à mes clients").'</a>';
			}
		$h .= '</div>';

		return $h;

	}

	/** L'objet de la campagne d'invitation, en texte : la campagne range son objet en texte et l'encode à l'affichage. */
	public static function getCampaignSubject(Producer $eProducer): string {
		return s("Adhérer à {value}", $eProducer['amap']['name']);
	}

	/** Le message de la campagne d'invitation, que le producteur relit et modifie avant de la programmer. */
	public static function getCampaignContent(Producer $eProducer): string {

		$eStructure = $eProducer['amap'];
		$url = encode(self::urlPublicAbsolute($eStructure));

		$h = '<p>'.s("Bonjour,").'</p>';
		$h .= '<p>'.s("Nous livrons les paniers de {amap}. Pour y adhérer, remplissez son formulaire d'adhésion : {url}", ['amap' => encode($eStructure['name']), 'url' => '<a href="'.$url.'">'.$url.'</a>']).'</p>';
		$h .= '<p>'.s("Le bureau de l'AMAP répond à chaque demande.").'</p>';

		return $h;

	}

	/**
	 * Le panneau d'acceptation, et sa pesée.
	 *
	 * ⚠️ Le delta se calcule sur la demande et jamais en dur : accepter un foyer dont la fiche est
	 * déjà active ne fait entrer personne, et une pesée qui annonce une conséquence fausse est pire
	 * qu'une pesée absente, parce qu'elle est lue et crue.
	 */
	public function accept(MembershipRequest $e, Configuration $eConfiguration, int $households, int $waiting, \Collection $cContractFull, \Collection $cSubscriptionInvitation = new \Collection()): \Panel {

		$form = new \util\FormUi();

		$name = '<b>'.encode($e['firstName'].' '.$e['lastName']).'</b>';
		$delta = $this->getDelta($e);

		$consequences = [];

		if(self::isPresent($e)) {

			if($e->isMembershipCovered()) {
				$title = s("Garder l'adhésion en cours");
			} else {
				$title = $e['renewed'] ? s("Renouveler l'adhésion") : s("Enregistrer l'adhésion");
				$consequences[] = ['icon' => 'person-check', 'text' => self::getMemberConsequence($e, $name)];
			}

		} else {

			$title = s("Faire entrer {name} dans l'AMAP", ['name' => encode($e['firstName'].' '.$e['lastName'])]);

			$consequences[] = ['icon' => 'person-plus', 'text' => $e['customer']->empty() ?
				s("{name} deviendra adhérent de {structure}.", ['name' => $name, 'structure' => encode($e['amap']['name'])]) :
				s("{name} fera de nouveau partie de l'AMAP, avec sa fiche d'ancien adhérent.", ['name' => $name])];

		}

		if($e->getCustomerPhoneNew() !== NULL) {
			$consequences[] = ['icon' => 'telephone', 'text' => self::getPhoneConsequence($e)];
		}

		// Le montant que `MembershipRequestLib::accept()` retiendra : aucun quand il reprend l'adhésion en
		// cours, celui de la demande, ou celui du tarif que le bureau choisit ici quand la demande est
		// arrivée sans cotisation.
		if($e->isMembershipCovered()) {
			$consequences[] = ['icon' => 'calendar-check', 'text' => s("Son adhésion court déjà jusqu'au {date}, sans nouvelle cotisation à encaisser.", ['date' => \util\DateUi::numeric($e['eMembershipCurrent']['endAt'], \util\DateUi::DATE)])];
		} else {

			$consequences[] = ['icon' => 'calendar-check', 'text' => self::getPeriodConsequence($e)];

			if($e->isPriceChosenOnAccept($eConfiguration)) {
				$consequences[] = ['icon' => 'cash-coin', 'text' => s("Sa cotisation sera celle du tarif choisi.")];
			} else {
				$consequences[] = ['icon' => 'cash-coin', 'text' => self::getAmountConsequence($e)];
			}

		}

		if($e['membershipDropped'] > 0.0) {
			$consequences[] = ['icon' => 'cash-coin', 'text' => self::getDroppedConsequence($e)];
		}

		foreach($cSubscriptionInvitation as $eSubscriptionInvitation) {
			$consequences[] = ['icon' => 'people', 'text' => s("{name} partagera le contrat {contract} de {holder}.", [
				'name' => $name,
				'contract' => '<b>'.encode($eSubscriptionInvitation['subscription']['contract']['name']).'</b>',
				'holder' => encode($eSubscriptionInvitation['subscription']['customer']->getName())
			])];
		}

		// Le rang se prend à l'accord, et c'est ce que le bureau donne en acceptant : il le lit donc
		// ici, pour les seuls contrats encore complets, ceux qui ont rouvert une place se souscrivant.
		if($cContractFull->notEmpty()) {
			$consequences[] = ['icon' => 'hourglass-split', 'text' => s("{name} prendra rang aujourd'hui sur la liste d'attente de {contracts}.", ['name' => $name, 'contracts' => self::getContractNames($cContractFull)])];
		}

		$consequences[] = ['icon' => 'envelope', 'text' => s("L'adhérent recevra un e-mail lui annonçant que sa demande est acceptée.")];

		// Rien à annoncer quand le delta est nul : accepter un foyer déjà client ne fait entrer
		// personne, et la place restante est la même après qu'avant.
		if($delta > 0) {
			$consequences = [...$consequences, ...self::getCapacityConsequences($eConfiguration, $households + $delta)];
		}

		$rest = [];

		if($waiting > 1) {
			$rest[] = p("L'autre demande reste à sa place dans la file.", "Les {value} autres demandes restent à leur place dans la file.", $waiting - 1);
		}

		$rest[] = s("Le formulaire public reste ouvert.");

		$h = $form->openAjax('/amap/membershipRequest:doAccept');

			$h .= $form->hidden('id', $e);

			if($e['origin'] !== NULL) {
				$h .= $form->hidden('origin', $e['origin']);
			}

			// Le tarif qu'attend la construction (`MembershipRequestLib::getPropertiesAccept()`), ou le montant
			// annoncé plus bas, que l'acceptation n'écrit pas à une autre valeur.
			if($e->isPriceChosenOnAccept($eConfiguration)) {
				$h .= $form->dynamicGroup($e, 'priceName*');
			} else if($e['amount'] !== NULL and $e->isMembershipCovered() === FALSE) {
				$h .= $form->hidden('amount', $e['amount']);
			}

			if($e->isMembershipCovered() === FALSE) {
				$h .= $form->hidden('period', $e->getPeriodRead());
			}

			$h .= \main\DesignUi::getWeigh(
				'info',
				'person-check',
				$title,
				NULL,
				$consequences,
				$rest,
				// Aucune marque : aucun geste du produit ne défait une acceptation, et l'adhésion qu'elle
				// crée vit ensuite sa propre vie sur la fiche de l'adhérent.
				NULL
			);

			$h .= '<div class="mt-1">'.$form->submit(s("Accepter la demande")).'</div>';

		$h .= $form->close();

		return new \Panel(
			id: 'panel-amap-membership-request-accept',
			title: s("Accepter la demande de {name}", ['name' => encode($e['firstName'].' '.$e['lastName'])]),
			subTitle: s("Reçue le {value}", \util\DateUi::numeric($e['createdAt'], \util\DateUi::DATE)),
			body: $h
		);

	}

	/** Quelqu'un que l'AMAP compte déjà parmi ses adhérents : accepter sa demande ne fait entrer personne. */
	private static function isPresent(MembershipRequest $e): bool {

		return (
			$e['customer']->notEmpty() and
			$e['customer']['status'] === \selling\Customer::ACTIVE
		);

	}

	/** À la place de la cotisation, pour l'ancien adhérent dont l'adhésion court encore (`MembershipRequestLib::fillMembershipKept()`). */
	public function getMembershipKept(MembershipRequest $e): string {

		if($e['eMembershipKept']->empty()) {
			return '';
		}

		return '<div class="util-block-info mt-2"><p>'.s("Votre adhésion court jusqu'au {value}. Vous n'avez pas de nouvelle cotisation à régler.", \util\DateUi::numeric($e['eMembershipKept']['endAt'], \util\DateUi::DATE)).'</p></div>';

	}

	/** La période que la demande paie : jusqu'à sa fin quand elle part d'aujourd'hui, en entier quand elle suit une adhésion. */
	private static function getMembershipTitle(MembershipRequest $e): string {

		$end = \util\DateUi::numeric($e['membershipEndAt'], \util\DateUi::DATE);

		if($e['membershipStartAt'] === \Clock::date()) {
			return s("Cotisation jusqu'au {value}", $end);
		} else {
			return s("Cotisation du {start} au {end}", ['start' => \util\DateUi::numeric($e['membershipStartAt'], \util\DateUi::DATE), 'end' => $end]);
		}

	}

	/**
	 * Ce que l'acceptation fait de la personne. Un adhérent présent n'entre pas : il renouvelle, ou il adhère quand
	 * l'AMAP le comptait sans adhésion enregistrée (`MembershipRequestLib::fillMembershipCovered()`).
	 */
	private static function getMemberConsequence(MembershipRequest $e, string $name): string {

		$values = [
			'name' => $name,
			'price' => encode((string)$e['priceName'])
		];

		if($e['renewed']) {
			return ($e['priceName'] === NULL) ?
				s("{name} renouvellera son adhésion.", $values) :
				s("{name} renouvellera son adhésion au tarif « {price} ».", $values);
		} else if(self::isPresent($e)) {
			return ($e['priceName'] === NULL) ?
				s("{name} adhérera.", $values) :
				s("{name} adhérera au tarif « {price} ».", $values);
		} else {
			return ($e['priceName'] === NULL) ?
				s("{name} deviendra adhérent.", $values) :
				s("{name} deviendra adhérent au tarif « {price} ».", $values);
		}

	}

	private static function getDroppedConsequence(MembershipRequest $e): string {
		return s("Sa précédente cotisation, qui reste à régler pour {value}, ne sera plus demandée.", \util\TextUi::money($e['membershipDropped']));
	}

	/** La cotisation que l'acceptation donne à encaisser. */
	private static function getAmountConsequence(MembershipRequest $e): string {

		if($e['amount'] === NULL or $e['amount'] === 0.0) {
			return s("Aucune cotisation n'est à encaisser.");
		} else if($e['method']->empty()) {
			return s("Sa cotisation de {value} est à encaisser.", \util\TextUi::money($e['amount']));
		} else {
			return s("Sa cotisation de {amount} est à encaisser par {method}.", [
				'amount' => \util\TextUi::money($e['amount']),
				'method' => \payment\MethodUi::getNameInSentence($e['method'])
			]);
		}

	}

	/** La période que l'acceptation enregistre, et la fin de l'adhésion qui court déjà (`MembershipRequestLib::fillPeriod()`). */
	private static function getPeriodConsequence(MembershipRequest $e): string {

		$values = [
			'start' => \util\DateUi::numeric($e['membershipStartAt'], \util\DateUi::DATE),
			'end' => \util\DateUi::numeric($e['membershipEndAt'], \util\DateUi::DATE)
		];

		if($e['membershipRunningEndAt'] === NULL) {
			return s("Son adhésion sera valide du {start} au {end}.", $values);
		} else {
			return s("Son adhésion court déjà jusqu'au {date}. La nouvelle sera valide du {start} au {end}.", $values + ['date' => \util\DateUi::numeric($e['membershipRunningEndAt'], \util\DateUi::DATE)]);
		}

	}

	/** Le numéro que la fiche existante reçoit de la demande, à côté de celui qu'elle perd. */
	private static function getPhoneConsequence(MembershipRequest $e): string {

		$values = [
			'phone' => encode($e->getCustomerPhoneNew()),
			'phoneBefore' => encode((string)$e['customer']['phone'])
		];

		if($e['customer']['phone'] === NULL) {
			return s("Son numéro de téléphone, {phone}, sera ajouté à sa fiche.", $values);
		} else {
			return s("Son numéro de téléphone, {phone}, remplacera {phoneBefore} sur sa fiche.", $values);
		}

	}

	/**
	 * Le panneau d'une acceptation en lot : une ligne par personne, son tarif, ce qu'elle partage et le
	 * rang qu'elle prend, puis ce que le lot fait ensemble. `$c` est ce que le formulaire poste, les
	 * demandes que la barre accepte ; `$cMembershipRequestSelected` toute la sélection, dont les demandes déjà
	 * tranchées et celles dont le tarif reste à choisir, nommées sans être postées.
	 */
	public function acceptCollection(\Collection $c, \Collection $cMembershipRequestSelected, Configuration $eConfiguration, int $households, int $waiting): \Panel {

		$form = new \util\FormUi();

		$count = $c->count();
		$consequences = [];
		$delta = 0;
		$created = 0;
		$paid = 0;
		$total = 0.0;

		// La même période pour tous se dit une fois, avec le montant du lot ; sinon chacun lit la sienne.
		$cMembershipRequestCreated = $c->find(fn(MembershipRequest $e) => $e->isMembershipCovered() === FALSE);

		$periods = array_unique($cMembershipRequestCreated->makeArray(fn(MembershipRequest $e) => $e->getPeriodRead()));
		$periodShared = (
			count($periods) === 1 and
			$cMembershipRequestCreated->contains(fn(MembershipRequest $e) => $e['membershipRunningEndAt'] !== NULL) === FALSE
		);

		foreach($c as $e) {

			$name = '<b>'.encode($e['firstName'].' '.$e['lastName']).'</b>';
			$delta += $this->getDelta($e);

			if($e->isMembershipCovered()) {
				$text = s("{name} garde son adhésion, qui court jusqu'au {date}, sans nouvelle cotisation à encaisser.", ['name' => $name, 'date' => \util\DateUi::numeric($e['eMembershipCurrent']['endAt'], \util\DateUi::DATE)]);
			} else {

				$created++;
				$total += (float)$e['amount'];

				if((float)$e['amount'] > 0.0) {
					$paid++;
				}

				$text = self::getMemberConsequence($e, $name).' '.self::getAmountConsequence($e);

			}

			if(
				$e['customer']->notEmpty() and
				$e['customer']['status'] === \selling\Customer::INACTIVE
			) {
				$text .= ' '.s("Sa fiche d'ancien adhérent sera reprise.");
			}

			if($e['membershipDropped'] > 0.0) {
				$text .= ' '.self::getDroppedConsequence($e);
			}

			if($e->getCustomerPhoneNew() !== NULL) {
				$text .= ' '.self::getPhoneConsequence($e);
			}

			if($periodShared === FALSE and $e->isMembershipCovered() === FALSE) {
				$text .= ' '.self::getPeriodConsequence($e);
			}

			$consequences[] = ['icon' => self::isPresent($e) ? 'person-check' : 'person-plus', 'text' => $text];

			foreach($e['cSubscriptionInvitation'] as $eSubscriptionInvitation) {
				$consequences[] = ['icon' => 'people', 'text' => s("{name} partagera le contrat {contract} de {holder}.", [
					'name' => $name,
					'contract' => '<b>'.encode($eSubscriptionInvitation['subscription']['contract']['name']).'</b>',
					'holder' => encode($eSubscriptionInvitation['subscription']['customer']->getName())
				])];
			}

			if($e['cContractFull']->notEmpty()) {
				$consequences[] = ['icon' => 'hourglass-split', 'text' => s("{name} prendra rang aujourd'hui sur la liste d'attente de {contracts}.", ['name' => $name, 'contracts' => self::getContractNames($e['cContractFull'])])];
			}

		}

		if($created > 0) {

			if($periodShared) {

				$eMembershipRequestCreated = $cMembershipRequestCreated->first();

				$consequences[] = ['icon' => 'calendar-check', 'text' => p("L'adhésion sera valide du {start} au {end}.", "Les {value} adhésions seront valides du {start} au {end}.", $created, [
					'start' => \util\DateUi::numeric($eMembershipRequestCreated['membershipStartAt'], \util\DateUi::DATE),
					'end' => \util\DateUi::numeric($eMembershipRequestCreated['membershipEndAt'], \util\DateUi::DATE)
				])];

			}

			// Une seule cotisation se lit déjà sur la ligne de la personne
			if($paid > 1) {
				$consequences[] = ['icon' => 'cash-coin', 'text' => s("Les {value} cotisations sont à encaisser, {total} en tout.", ['value' => $paid, 'total' => \util\TextUi::money($total)])];
			}

		}

		$consequences[] = ['icon' => 'envelope', 'text' => ($count === 1) ?
			s("La personne recevra un e-mail lui annonçant que sa demande est acceptée.") :
			s("Chacun recevra un e-mail lui annonçant que sa demande est acceptée.")];

		if($delta > 0) {
			$consequences = [...$consequences, ...self::getCapacityConsequences($eConfiguration, $households + $delta)];
		}

		$rest = self::getAnswered($cMembershipRequestSelected);
		$priced = 0;

		foreach($cMembershipRequestSelected as $e) {
			if($e['status'] === MembershipRequest::WAITING and $e->isPriceChosenOnAccept($eConfiguration)) {
				$priced++;
				$rest[] = s("{name} reste dans la file, acceptez sa demande seule pour choisir son tarif.", ['name' => '<b>'.encode($e['firstName'].' '.$e['lastName']).'</b>']);
			}
		}

		$others = $waiting - $count - $priced;

		if($others > 0) {
			$rest[] = p("L'autre demande reste à sa place dans la file.", "Les {value} autres demandes restent à leur place dans la file.", $others);
		}

		$rest[] = s("Le formulaire public reste ouvert.");

		$h = $form->openAjax('/amap/membershipRequest:doAcceptCollection');

			foreach($c as $e) {

				$h .= $form->hidden('ids[]', $e);

				// Le montant et la période annoncés, comme l'acceptation d'une seule demande (`accept()`)
				if($e['amount'] !== NULL and $e->isMembershipCovered() === FALSE) {
					$h .= $form->hidden('amounts['.$e['id'].']', $e['amount']);
				}

				if($e->isMembershipCovered() === FALSE) {
					$h .= $form->hidden('periods['.$e['id'].']', $e->getPeriodRead());
				}

			}

			$h .= \main\DesignUi::getWeigh(
				'info',
				'person-check',
				$c->contains(fn(MembershipRequest $e) => self::isPresent($e)) ?
					p("Accepter {value} demande", "Accepter {value} demandes", $count) :
					p("Faire entrer {value} personne dans l'AMAP", "Faire entrer {value} personnes dans l'AMAP", $count),
				NULL,
				$consequences,
				$rest,
				// Aucune marque, comme l'acceptation d'une seule demande (`accept()`).
				NULL
			);

			$h .= '<div class="mt-1">'.$form->submit(p("Accepter la demande", "Accepter les {value} demandes", $count)).'</div>';

		$h .= $form->close();

		return new \Panel(
			id: 'panel-amap-membership-request-accept-collection',
			title: p("Accepter {value} demande", "Accepter {value} demandes", $count),
			subTitle: self::getReceivedRange($c),
			body: $h
		);

	}

	/**
	 * Le panneau d'un refus en lot. Le même message part à chaque personne, d'un seul champ.
	 */
	public function refuseCollection(\Collection $c, \Collection $cMembershipRequestSelected, Configuration $eConfiguration, int $households): \Panel {

		$form = new \util\FormUi();

		$count = $c->count();
		$consequences = [];
		$first = TRUE;

		foreach($c as $e) {

			$consequences[] = $first ?
				self::getRefusedConsequence($e) :
				['icon' => 'envelope', 'text' => s("{name} recevra le même e-mail.", ['name' => '<b>'.encode($e['firstName'].' '.$e['lastName']).'</b>'])];
			$first = FALSE;

		}

		$consequences[] = self::getClosedConsequence($count);

		$rest = self::getAnswered($cMembershipRequestSelected);

		// Le refus ne change pas le nombre d'adhérents : la capacité se dit comme elle reste.
		if($eConfiguration['formCapacity'] !== NULL) {

			$values = [
				'households' => p("{value} adhérent", "{value} adhérents", $households),
				'places' => p("{value} place", "{value} places", $eConfiguration['formCapacity'])
			];

			if($eConfiguration->isCollectiveOverCapacity($households)) {
				$rest[] = s("L'AMAP dépasse toujours sa capacité, {households} pour {places}.", $values);
			} else if($eConfiguration->isCollectiveFull($households)) {
				$rest[] = s("L'AMAP reste complète, {households} pour {places}.", $values);
			} else {
				$rest[] = p("Il reste {value} place libre.", "Il reste {value} places libres.", $eConfiguration['formCapacity'] - $households);
			}

		}

		$h = $form->openAjax('/amap/membershipRequest:doRefuseCollection');

			foreach($c as $e) {
				$h .= $form->hidden('ids[]', $e);
			}

			$h .= \main\DesignUi::getWeigh(
				'danger',
				'person-x',
				p("Refuser {value} demande d'adhésion", "Refuser {value} demandes d'adhésion", $count),
				NULL,
				$consequences,
				$rest,
				// Aucun geste ne rouvre une demande refusée.
				FALSE
			);

			$h .= self::getRefusedReason($form, $count);

			$h .= $form->group(content: $form->submit(p("Refuser la demande", "Refuser les {value} demandes", $count), ['class' => 'btn btn-danger']));

		$h .= $form->close();

		return new \Panel(
			id: 'panel-amap-membership-request-refuse-collection',
			title: p("Refuser {value} demande", "Refuser {value} demandes", $count),
			subTitle: ($cMembershipRequestSelected->count() > $count) ? s("{value} sélectionnées", $cMembershipRequestSelected->count()) : NULL,
			body: $h
		);

	}

	/** L'e-mail que la personne reçoit d'un refus, seul ou en lot. */
	private static function getRefusedConsequence(MembershipRequest $e): array {
		return ['icon' => 'envelope', 'text' => s("{name} recevra un e-mail lui annonçant que le bureau ne peut pas donner suite à sa demande.", ['name' => '<b>'.encode($e['firstName'].' '.$e['lastName']).'</b>'])];
	}

	/** Ce que deviennent les demandes refusées, qu'aucun geste ne rouvre. */
	private static function getClosedConsequence(int $count): array {
		return ['icon' => 'x-circle', 'text' => p("Sa demande passera dans les demandes refusées, et vous ne pourrez pas la rouvrir.", "Leurs {value} demandes passeront dans les demandes refusées, et vous ne pourrez pas les rouvrir.", $count)];
	}

	/** Le message du refus, posé sur une demande neuve : aucune n'en porte avant d'être refusée. */
	private static function getRefusedReason(\util\FormUi $form, int $count): string {

		return $form->dynamicGroup(new MembershipRequest(), 'refusedReason', function(\PropertyDescriber $d) use ($count) {
			$d->label = p("Message à la personne", "Message aux {value} personnes", $count);
			$d->after = \util\FormUi::info(p("La personne reçoit ce message avec le refus. Sans message, elle reçoit le refus sans explication.", "Les {value} personnes reçoivent ce message avec le refus. Sans message, chacune reçoit le refus sans explication.", $count));
		});

	}

	/** Les demandes de la sélection qu'un autre membre du bureau a tranchées depuis l'affichage de la liste. */
	protected static function getAnswered(\Collection $cMembershipRequestSelected): array {

		$rest = [];

		foreach($cMembershipRequestSelected as $e) {
			if($e['status'] !== MembershipRequest::WAITING) {
				$rest[] = s("{name} a déjà reçu une réponse. Sa demande reste telle quelle, sans nouvel e-mail.", ['name' => '<b>'.encode($e['firstName'].' '.$e['lastName']).'</b>']);
			}
		}

		return $rest;

	}

	/** Les dates d'arrivée d'un lot, dans l'ordre où `MembershipRequestLib::prepareCollection()` le range. */
	protected static function getReceivedRange(\Collection $c): string {

		$first = \util\DateUi::numeric($c->first()['createdAt'], \util\DateUi::DATE);
		$last = \util\DateUi::numeric($c->last()['createdAt'], \util\DateUi::DATE);

		return ($first === $last) ?
			s("Reçues le {value}", $first) :
			s("Reçues du {first} au {last}", ['first' => $first, 'last' => $last]);

	}

	protected static function getContractNames(\Collection $cContract): string {
		return implode(', ', $cContract->makeArray(fn(Contract $eContract) => '<b>'.encode($eContract['name']).'</b>'));
	}

	/**
	 * Ce qu'un foyer de plus fait à la capacité, en conséquence de pesée : l'acceptation d'une demande
	 * et la saisie d'un adhérent par le bureau la disent de la même phrase, le bureau pouvant dépasser
	 * dans les deux cas. Aucune quand il reste de la place après lui, ni sans capacité déclarée.
	 *
	 * Dépasser est une alerte, être complet est un état : les deux ne portent donc pas le même
	 * pictogramme.
	 */
	public static function getCapacityConsequences(Configuration $eConfiguration, int $householdsAfter): array {

		if($eConfiguration['formCapacity'] === NULL) {
			return [];
		}

		$values = [
			'households' => '<b>'.p("{value} adhérent", "{value} adhérents", $householdsAfter).'</b>',
			'places' => p("{value} place", "{value} places", $eConfiguration['formCapacity'])
		];

		if($eConfiguration->isCollectiveOverCapacity($householdsAfter)) {
			return [['icon' => 'exclamation-triangle', 'text' => s("L'AMAP dépassera sa capacité, {households} pour {places}.", $values)]];
		} else if($eConfiguration->isCollectiveFull($householdsAfter)) {
			return [['icon' => 'people', 'text' => s("L'AMAP sera complète, {households} pour {places}.", $values)]];
		} else {
			return [];
		}

	}

	/** Une demande sans client, ou dont le client est retiré, fait entrer un foyer de plus ; un client déjà actif, aucun. */
	protected function getDelta(MembershipRequest $e): int {
		return self::isPresent($e) ? 0 : 1;
	}

	public function refuse(MembershipRequest $e): \Panel {

		$form = new \util\FormUi();

		$h = $form->openAjax('/amap/membershipRequest:doRefuse');

			$h .= $form->hidden('id', $e);

			if($e['origin'] !== NULL) {
				$h .= $form->hidden('origin', $e['origin']);
			}

			$h .= \main\DesignUi::getWeigh(
				'danger',
				'person-x',
				NULL,
				NULL,
				[self::getRefusedConsequence($e), self::getClosedConsequence(1)],
				[],
				// Aucun geste ne rouvre une demande refusée.
				FALSE
			);

			$h .= self::getRefusedReason($form, 1);

			$h .= $form->group(content: $form->submit(s("Refuser la demande"), ['class' => 'btn btn-danger']));

		$h .= $form->close();

		return new \Panel(
			id: 'panel-amap-membership-request-refuse',
			title: s("Refuser la demande de {name}", ['name' => encode($e['firstName'].' '.$e['lastName'])]),
			subTitle: s("Reçue le {value}", \util\DateUi::numeric($e['createdAt'], \util\DateUi::DATE)),
			body: $h
		);

	}

	/** Le lien qui confirme l'adresse, le seul endroit où le jeton s'écrit. */
	public static function getConfirmMail(MembershipRequest $e): array {

		$eStructure = $e['amap'];

		$intro = s("Bonjour {value},", encode($e['firstName']));
		$text = p("Pour que votre demande d'adhésion arrive au bureau de l'AMAP, confirmez votre adresse e-mail. Le lien vaut {value} jour.", "Pour que votre demande d'adhésion arrive au bureau de l'AMAP, confirmez votre adresse e-mail. Le lien vaut {value} jours.", $e['eConfiguration']['formConfirmDays']);
		$url = self::urlConfirmAbsolute($e);

		$rows = \main\MailStructureUi::getText($intro);
		$rows .= \main\MailStructureUi::getText($text);
		$rows .= \main\MailStructureUi::getAction(s("Confirmer mon adresse"), $url);

		return \main\MailStructureUi::formatRows($eStructure, s("Confirmez votre demande d'adhésion à {value}", $eStructure['name']), \main\MailStructureUi::toText($intro."\n\n".$text)."\n\n".$url, $rows);

	}

	/** R-73 : le bureau apprend la demande, et l'adresse mène à l'écran qui la tranche. */
	public static function getReceivedMail(MembershipRequest $e): array {

		$eStructure = $e['amap'];

		$items = [
			[s("Nom"), encode($e['firstName'].' '.$e['lastName'])],
			[s("Adresse e-mail"), encode($e['email'])],
			[s("Téléphone"), encode($e['phone'])]
		];

		$intro = s("Bonjour,")."\n\n".s("Une demande d'adhésion vient d'arriver par le formulaire public.");
		$url = \Lime::getUrl().self::urlList($eStructure);

		$rows = \main\MailStructureUi::getText(nl2br($intro));
		$rows .= \main\MailStructureUi::getItems($items);
		$rows .= \main\MailStructureUi::getAction(s("Voir les demandes"), $url);

		$text = $intro."\n\n".\main\MailStructureUi::getItemsText($items)."\n".$url;

		return \main\MailStructureUi::formatRows($eStructure, s("Demande d'adhésion de {name}", ['name' => $e['firstName'].' '.$e['lastName']]), $text, $rows);

	}

	/**
	 * L'acceptation mène à l'accueil de l'AMAP par l'entrée, qui rattache le compte en passant. Une
	 * adresse sans compte en reçoit d'abord l'invitation, par un second e-mail.
	 */
	public static function getAcceptedMail(MembershipRequest $e): array {

		$e->expects(['hasAccount']);

		$eStructure = $e['amap'];

		$intro = s("Bonjour {value},", encode($e['firstName']));
		$text = s("Le bureau de {value} a accepté votre demande d'adhésion.", encode($eStructure['name']));
		$url = \Lime::getUrl().HomeUi::urlEnter($eStructure);

		$rows = \main\MailStructureUi::getText($intro);
		$rows .= \main\MailStructureUi::getText($text);

		if($e['hasAccount']) {
			$rows .= \main\MailStructureUi::getAction(s("Entrer dans l'AMAP"), $url);
			$content = \main\MailStructureUi::toText($intro."\n\n".$text)."\n\n".$url;
		} else {
			$account = s("Vous allez recevoir un second e-mail pour créer votre compte et entrer dans l'AMAP.");
			$rows .= \main\MailStructureUi::getText($account);
			$content = \main\MailStructureUi::toText($intro."\n\n".$text."\n\n".$account);
		}

		return \main\MailStructureUi::formatRows($eStructure, s("Votre adhésion à {value} est acceptée", $eStructure['name']), $content, $rows);

	}

	/** Le message du bureau part avec le refus ; sans message, le foyer reçoit le refus sans explication. */
	public static function getRefusedMail(MembershipRequest $e): array {

		$eStructure = $e['amap'];

		$content = s("Bonjour {value},", encode($e['firstName']))."\n\n";
		$content .= s("Le bureau de {value} ne peut pas donner suite à votre demande d'adhésion.", encode($eStructure['name']));

		if($e['refusedReason'] !== NULL) {
			$content .= "\n\n".encode($e['refusedReason']);
		}

		return \main\MailStructureUi::format($eStructure, s("Votre demande d'adhésion à {value}", $eStructure['name']), $content);

	}

	/** Les trois champs facultatifs, dans l'ordre de `MembershipRequest::FIELDS` : l'écran de réglages les propose, le formulaire public les rend. */
	public static function getFieldLabels(): array {

		return [
			MembershipRequest::FIELD_ADDRESS => s("Adresse postale"),
			MembershipRequest::FIELD_HOUSEHOLD => s("Nombre de personnes du ménage"),
			MembershipRequest::FIELD_CHARTER => s("Acceptation de la charte")
		];

	}

	/**
	 * Les mêmes trois champs, en questions, pour l'écran de réglages qui les pose en oui/non.
	 *
	 * Une seconde liste et non un détournement de `getFieldLabels()` : celle-là nomme le champ et sert
	 * aussi le formulaire public et la file, où « Demander l'adresse postale » n'aurait aucun sens.
	 * Un nom de champ posé en face d'un oui/non se lirait « y a-t-il une adresse ? ».
	 */
	public static function getFieldQuestions(): array {

		return [
			MembershipRequest::FIELD_ADDRESS => s("Demander l'adresse postale"),
			MembershipRequest::FIELD_HOUSEHOLD => s("Demander le nombre de personnes du ménage"),
			MembershipRequest::FIELD_CHARTER => s("Faire accepter la charte")
		];

	}

	/** Ce que demande chaque champ facultatif, dans une liste qui suit « Ce que le formulaire demande ». */
	public static function getFieldNames(): array {

		return [
			MembershipRequest::FIELD_ADDRESS => s("l'adresse postale"),
			MembershipRequest::FIELD_HOUSEHOLD => s("le nombre de personnes du ménage"),
			MembershipRequest::FIELD_CHARTER => s("l'acceptation de la charte")
		];

	}

	public static function getStatusLabels(): array {

		return [
			MembershipRequest::WAITING => s("En attente"),
			MembershipRequest::ACCEPTED => s("Acceptées"),
			MembershipRequest::REFUSED => s("Refusées")
		];

	}

	public static function p(string $property): \PropertyDescriber {

		$d = MembershipRequest::model()->describer($property, [
			'firstName' => s("Prénom"),
			'lastName' => s("Nom"),
			'email' => s("Adresse e-mail"),
			'phone' => s("Téléphone"),
			'contracts' => s("Liste d'attente"),
			'priceName' => s("Tarif de la cotisation"),
			'refusedReason' => s("Message à la personne"),
			'status' => s("État")
		]);

		switch($property) {

			case 'email' :
				// La même phrase pour tout le monde, et posée par le describer : rien de ce que
				// l'écran affiche ne dépend de l'adresse saisie, sans quoi un formulaire anonyme
				// dirait à qui l'interroge quelles adresses le collectif connaît.
				$d->after = \util\FormUi::info(s("Déjà adhérent ? Indiquez l'adresse e-mail que l'AMAP connait."));
				break;

			case 'status' :
				$d->values = self::getStatusLabels();
				break;

			case 'contracts' :
				$d->field = function(\util\FormUi $form, MembershipRequest $e) {

					$e->expects(['cContractFull']);

					$values = [];

					foreach($e['cContractFull'] as $eContract) {
						$values[$eContract['id']] = s("{contract}, {producer}", ['contract' => encode($eContract['name']), 'producer' => encode($eContract['producer']['producer']['name'])]);
					}

					return $form->checkboxes('contracts[]', $values, $e['contracts'], ['all' => FALSE]);

				};
				// Le rang ne se voit pas d'ici, et c'est la seule chose que le foyer ne peut pas deviner.
				$d->after = \util\FormUi::info(s("Ces contrats sont complets. Vous prendrez rang sur leur liste d'attente le jour où le bureau acceptera votre demande."));
				break;

			// Le tarif que le bureau choisit en acceptant une demande reçue sans cotisation. Rien n'est coché
			// quand il y en a plusieurs : le foyer n'en a choisi aucun, et le premier n'est pas plus le sien
			// qu'un autre. Un tarif seul n'impose rien à personne, il est coché. Le champ se poste sous le nom
			// `price`, mais l'étape `offered` refuse `priceName` : le groupe porte le nom de la propriété pour
			// que le refus se pose sous le champ.
			case 'priceName' :
				$d->wrapper = 'priceName';
				$d->field = function(\util\FormUi $form, MembershipRequest $e) {

					$e->expects(['eConfiguration']);

					$cMembershipPrice = $e['eConfiguration']['cMembershipPrice'];

					return MembershipUi::getPriceChoices($form, $cMembershipPrice, ($cMembershipPrice->count() === 1) ? $cMembershipPrice->first() : new MembershipPrice());

				};
				break;

			case 'refusedReason' :
				$d->field = 'textarea';
				$d->attributes = ['rows' => 3];
				break;

		}

		return $d;

	}

}
?>
