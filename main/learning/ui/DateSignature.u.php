<?php
namespace learning;

/**
 * L'émargement électronique d'une date (planche du 18/12) : sa ligne sur la fiche de la date, le bloc
 * où l'encadrement suit les signatures de chaque demi-journée, le QR code de la salle, la signature sur
 * l'appareil de l'encadrement et la clôture, puis, côté stagiaire, la page où l'on signe au doigt, celle
 * où l'on se nomme après le QR code, et l'e-mail du lien.
 *
 * Une signature se rend en SVG depuis ses traits, des nombres seuls (`DateSignature::properties()`) ; une
 * signature sans trait se rend par le nom de la personne en écriture manuscrite (décidé le 2026-12-18).
 */
class DateSignatureUi {

	public function __construct() {

		\Asset::css('learning', 'learning.css');

	}

	public static function urlSign(\structure\Community $eCommunity, string $token, ?string $slot = NULL): string {
		return \structure\CommunityUi::url($eCommunity).'/emargement/'.$token.($slot === NULL ? '' : '?'.http_build_query(['slot' => $slot]));

	}

	public static function urlIdentify(\structure\Community $eCommunity, Date $eDate): string {
		return DatePublicUi::urlDate($eCommunity, $eDate).'/emargement';
	}

	/**
	 * La ligne « Émargement » de la fiche de la date : le mode, et le bouton qui choisit l'autre d'un geste
	 * tant que personne n'a signé. Ensuite la ligne dit depuis quand le mode tient, puis la clôture.
	 */
	public function getRecordItem(Date $eDate): string {

		if($eDate->acceptSigning() === FALSE) {
			return '';
		}

		$eDate->expects(['signingFirstAt']);

		if($eDate->isSigningElectronic() === FALSE) {
			$value = s("Feuille papier");
		} else if($eDate['signingClosedAt'] !== NULL) {
			$value = s("Signature électronique");
			$value .= '<div class="util-annotation">'.s("Close le {date} à {time} par {name}", [
				'date' => \util\DateUi::numeric($eDate['signingClosedAt'], \util\DateUi::DATE),
				'time' => \util\DateUi::textual($eDate['signingClosedAt'], \util\DateUi::TIME_HOUR_MINUTE),
				'name' => $eDate['signingClosedBy']->getName(),
			]).'</div>';
		} else if($eDate['signingFirstAt'] !== NULL) {
			$value = s("Signature électronique");
			$value .= '<div class="util-annotation">'.s("Première signature le {date} à {time}", [
				'date' => \util\DateUi::numeric($eDate['signingFirstAt'], \util\DateUi::DATE),
				'time' => \util\DateUi::textual($eDate['signingFirstAt'], \util\DateUi::TIME_HOUR_MINUTE),
			]).'</div>';
		} else {
			$value = s("Signature électronique");
		}

		[$signing, $label] = $eDate->isSigningElectronic()
			? [Date::PAPER, s("Passer à la feuille papier")]
			: [Date::ELECTRONIC, s("Passer à la signature électronique")];

		$action = $eDate->assertSwitchSigning()
			? '<a data-ajax="/learning/dateSignature:doSwitch" post-id="'.$eDate['id'].'" post-signing="'.$signing.'" class="btn btn-sm btn-outline-primary" data-waiter>'.$label.'</a>'
			: '';

		return \main\DesignUi::getRecordItem(s("Émargement"), '<span id="learning-date-signing-mode">'.$value.'</span>', $action);

	}

	/**
	 * Le bloc de l'émargement électronique, sous la fiche de la date : les gestes de l'encadrement, une puce
	 * par demi-journée, puis chaque personne confirmée et sa signature de la demi-journée regardée.
	 */
	public function getSection(Date $eDate, \Collection $cDateEnrollment, ?string $slotKey): string {

		if(
			$eDate->acceptSigning() === FALSE or
			$eDate->isSigningElectronic() === FALSE or
			$eDate['slots'] === [] or
			$slotKey === NULL
		) {
			return '';
		}

		$slots = $eDate['slots'];
		$slot = $slots[$slotKey];
		$open = $eDate->acceptSign();

		$buttons = '';

		if($open) {
			$buttons .= '<a href="/learning/dateSignature:qr?id='.$eDate['id'].'" class="btn btn-outline-primary">'.\Asset::icon('qr-code').' '.s("Afficher le QR code").'</a>';
			$buttons .= '<a data-ajax="/learning/dateSignature:doSendLinks" post-id="'.$eDate['id'].'" class="btn btn-outline-primary" '.attr('data-confirm', s("Envoyer le lien de signature et le code par e-mail à chaque personne confirmée ?")).' data-waiter>'.\Asset::icon('envelope').' '.s("Envoyer les liens par e-mail").'</a>';
		}

		if($eDate->acceptCloseSigning()) {
			$buttons .= '<a href="/learning/dateSignature:close?id='.$eDate['id'].'" class="btn btn-primary">'.\Asset::icon('pen').' '.s("Contresigner et clore l'émargement").'</a>';
		}

		$h = '<div id="learning-date-signing" class="learning-signing mb-2">';

			$h .= \main\DesignUi::getTitle('h3', s("Émargement"), ($buttons === '') ? '' : \main\DesignUi::getActionBar($buttons));

			$chips = '';

			foreach($slots as $key => $slotItem) {

				$label = self::getSlotLabel($slotItem, short: TRUE);

				if($open and DateSignature::isOpen($slotItem)) {
					$label .= ' <span class="badge badge-success badge-dot">'.s("Ouvert").'</span>';
				} else if(DateSignature::isEnded($slotItem)) {
					$label .= ' '.\Asset::icon('check-lg');
				}

				$chips .= \main\DesignUi::getChip('a', $label, $key === $slotKey, states: ['link'], attributes: ['href' => DateEnrollmentUi::urlList($eDate).'?slot='.$key.'#learning-date-signing']);

			}

			$h .= \main\DesignUi::getFilter(s("Demi-journée"), \main\DesignUi::getChips($chips, 'scroll'), inline: TRUE, class: 'mb-1');

			$signed = $cDateEnrollment->find(fn(DateEnrollment $eDateEnrollment) => isset($eDateEnrollment['signatures'][$slotKey]))->count();
			$count = p("{value} signature sur {total}", "{value} signatures sur {total}", $signed, ['total' => $cDateEnrollment->count()]);

			$hours = [
				'start' => \util\DateUi::textual($slot['startAt'], \util\DateUi::TIME_HOUR_MINUTE),
				'end' => \util\DateUi::textual($slot['endAt'], \util\DateUi::TIME_HOUR_MINUTE),
			];

			if($open === FALSE) {
				$state = s("Émargement clos").' · '.$count;
			} else if(DateSignature::isOpen($slot)) {
				$state = s("Ouvert de {start} à {end}", $hours).' · '.$count;
			} else if(DateSignature::isEnded($slot)) {
				$state = s("Terminé à {end}", $hours).' · '.$count.' · '.s("Rattrapage possible jusqu'à la clôture");
			} else {
				$state = s("Sera ouvert à {start}", $hours);
			}

			$h .= '<p class="util-annotation mb-1">'.$state.'</p>';

			if($cDateEnrollment->empty()) {
				$h .= \main\DesignUi::getBlockEmpty(s("Aucune personne confirmée"));
			} else {

				$h .= '<div class="util-table learning-table-signing util-table-stack util-table-stack-line util-list-cards">';

					$h .= '<div class="util-table-head">';
						$h .= '<div>'.s("Stagiaire").'</div>';
						$h .= '<div>'.s("Signature").'</div>';
						$h .= '<div></div>';
					$h .= '</div>';

					foreach($cDateEnrollment as $eDateEnrollment) {
						$h .= $this->getLine($eDate, $eDateEnrollment, $slot, $slotKey);
					}

				$h .= '</div>';

			}

		$h .= '</div>';

		return $h;

	}

	protected function getLine(Date $eDate, DateEnrollment $eDateEnrollment, array $slot, string $slotKey): string {

		$eDateSignature = $eDateEnrollment['signatures'][$slotKey] ?? new DateSignature();

		$h = '<div class="util-table-row util-table-row-open">';

			$h .= '<div><b>'.$eDateEnrollment->getName().'</b><div class="util-annotation">'.DateEnrollmentUi::getStructure($eDateEnrollment).'</div></div>';

			$h .= '<div class="util-table-stack-line-value" data-label="'.s("Signature").'">';

				if($eDateSignature->notEmpty()) {
					$h .= $this->getSignature($eDateSignature);
				} else if(DateSignature::isStarted($slot)) {
					$h .= '<span class="badge badge-neutral badge-dot">'.s("Pas encore signé").'</span>';
				} else {
					$h .= '<span class="util-none">'.s("Pas encore ouvert").'</span>';
				}

			$h .= '</div>';

			$h .= '<div class="text-end util-table-stack-line-value">';

				if(
					$eDateSignature->empty() and
					$eDate->acceptSign() and
					DateSignature::isStarted($slot)
				) {

					$items = '';

					if($eDateEnrollment->getEmail() !== NULL) {
						$items .= '<a data-ajax="/learning/dateSignature:doSendLink" post-id="'.$eDateEnrollment['id'].'" class="dropdown-item" data-waiter>'.s("Envoyer son lien par e-mail").'</a>';
					}

					$items .= '<a href="/learning/dateSignature:device?id='.$eDateEnrollment['id'].'&slot='.$slotKey.'" class="dropdown-item">'.s("Le faire signer sur cet appareil").'</a>';

					$h .= \main\DesignUi::getGear($items, $eDateEnrollment->getName(), 'btn-sm');

				}

			$h .= '</div>';

		$h .= '</div>';

		return $h;

	}

	/**
	 * Une signature, son heure, et ce qui la distingue : le rattrapage, l'appareil de l'encadrement.
	 */
	public function getSignature(DateSignature $eDateSignature): string {

		$h = self::getSvg($eDateSignature, 'learning-signature');

		if($eDateSignature['late']) {
			$h .= ' <span class="badge badge-warning badge-dot">'.s("Rattrapage le {date} à {time}", [
				'date' => \util\DateUi::numeric($eDateSignature['signedAt'], \util\DateUi::DAY_MONTH),
				'time' => \util\DateUi::textual($eDateSignature['signedAt'], \util\DateUi::TIME_HOUR_MINUTE),
			]).'</span>';
		} else {
			$h .= ' <span class="badge badge-success badge-dot">'.\util\DateUi::textual($eDateSignature['signedAt'], \util\DateUi::TIME_HOUR_MINUTE).'</span>';
		}

		if($eDateSignature['via'] === DateSignature::DEVICE) {
			$h .= '<div class="util-annotation">'.s("Sur l'appareil de l'encadrement · {value}", encode($eDateSignature['reason'])).'</div>';
		}

		return $h;

	}

	/**
	 * Les traits en chemins SVG, ou le nom en écriture manuscrite. Les coordonnées sont des millièmes de la
	 * zone, que le format de `strokes` borne à des nombres.
	 */
	public static function getSvg(DateSignature $eDateSignature, string $class = ''): string {

		$classAttribute = ($class === '') ? '' : ' class="'.$class.'"';

		// Un nom long se resserre dans la largeur de la zone plutôt que d'en déborder.
		if($eDateSignature->isTyped()) {
			$length = (mb_strlen($eDateSignature['name']) > 14) ? ' textLength="940" lengthAdjust="spacingAndGlyphs"' : '';
			return '<svg'.$classAttribute.' viewBox="0 0 1000 300" preserveAspectRatio="xMidYMid meet"><text x="500" y="200" text-anchor="middle"'.$length.' class="learning-signature-typed">'.encode($eDateSignature['name']).'</text></svg>';
		}

		$paths = [];

		foreach(explode(';', $eDateSignature['strokes']) as $stroke) {

			$points = explode(' ', $stroke);

			if(count($points) === 1) {
				$points[] = $points[0];
			}

			$paths[] = 'M'.implode(' L', $points);

		}

		return '<svg'.$classAttribute.' viewBox="0 0 1000 300" preserveAspectRatio="xMidYMid meet"><path d="'.implode(' ', $paths).'" fill="none" stroke="#1d3a6b" stroke-width="10" stroke-linecap="round" stroke-linejoin="round"/></svg>';

	}

	/**
	 * « Lundi matin », ou « Lundi 15 février, matin » en entier.
	 */
	public static function getSlotLabel(array $slot, bool $short = FALSE): string {

		$day = DateUi::getDayName($slot['day']);

		if($short === FALSE) {
			$day .= ' '.\util\DateUi::textual($slot['day'], \util\DateUi::DAY_MONTH);
		}

		return match($slot['half']) {
			DateSignature::MORNING => $short ? s("{day} matin", ['day' => $day]) : s("{day}, matin", ['day' => $day]),
			DateSignature::AFTERNOON => $short ? s("{day} après-midi", ['day' => $day]) : s("{day}, après-midi", ['day' => $day]),
		};

	}

	/**
	 * Le QR code que l'encadrement projette dans la salle : il mène à la page où chacun donne son nom et son
	 * code.
	 */
	public function getQr(Date $eDate, \structure\Community $eCommunity, ?string $slotKey, string $qr): \Panel {

		$url = self::urlIdentify($eCommunity, $eDate);

		$h = '<div class="text-center">';
			$h .= '<div class="learning-signing-qr"><img src="data:image/svg+xml;base64,'.base64_encode($qr).'" class="learning-signing-qr-code" alt="'.encode($url).'"/></div>';
			$h .= '<p class="mt-1"><b>'.encode(preg_replace('/^https?:\/\//', '', $url)).'</b></p>';
		$h .= '</div>';

		return new \Panel(
			id: 'panel-learning-signing-qr',
			title: ($slotKey === NULL) ? s("Émargement") : s("Émargement du {value}", mb_strtolower(self::getSlotLabel($eDate['slots'][$slotKey], short: TRUE))),
			subTitle: s("Scannez ce code avec votre téléphone"),
			body: $h,
			width: \Panel::LARGE
		);

	}

	/**
	 * La signature d'une personne sur l'appareil de l'encadrement, avec sa raison, que le journal garde.
	 */
	public function getDevice(DateEnrollment $eDateEnrollment, array $slot, string $slotKey): \Panel {

		$form = new \util\FormUi();

		$h = $form->openAjax('/learning/dateSignature:doDevice', ['class' => 'learning-signing-form']);

			$h .= $form->hidden('id', $eDateEnrollment);
			$h .= $form->hidden('slot', $slotKey);

			if(DateSignature::isEnded($slot)) {
				$h .= '<div class="util-block-info mb-1">'.s("Cette demi-journée est terminée. La signature sera notée comme un rattrapage, à l'heure où la personne signe.").'</div>';
			}

			$h .= $form->dynamicGroup(new DateSignature(), 'reason');
			$h .= $this->getPad($form, $eDateEnrollment->getSignerName());

			$h .= '<p class="util-annotation mt-1">'.s("Sur cet appareil, la signature sera notée dans le journal avec votre nom et la raison.").'</p>';

			$h .= $form->submit(s("Signer"), ['class' => 'btn btn-primary mt-1']);

		$h .= $form->close();

		return new \Panel(
			id: 'panel-learning-signing-device',
			title: $eDateEnrollment->getName(),
			subTitle: self::getSlotLabel($slot),
			body: $h,
			width: \Panel::SHORT
		);

	}

	/**
	 * La clôture : ce que chaque demi-journée a reçu, puis la contresignature de l'encadrement.
	 */
	public function getClose(Date $eDate, \Collection $cDateEnrollment, string $supervisorName): \Panel {

		$form = new \util\FormUi();

		$items = '';

		foreach($eDate['slots'] as $key => $slot) {

			$signed = $cDateEnrollment->find(fn(DateEnrollment $eDateEnrollment) => isset($eDateEnrollment['signatures'][$key]))->count();

			$items .= \main\DesignUi::getRecordItem(self::getSlotLabel($slot, short: TRUE), p("{value} signature sur {total}", "{value} signatures sur {total}", $signed, ['total' => $cDateEnrollment->count()]));

		}

		$h = \main\DesignUi::getRecord('<ul class="util-record-list">'.$items.'</ul>', layout: 'plain', class: 'mb-1');

		$h .= $form->openAjax('/learning/dateSignature:doClose', ['class' => 'learning-signing-form']);

			$h .= $form->hidden('id', $eDate);
			$h .= $this->getPad($form, $supervisorName);

			$h .= '<p class="util-annotation mt-1">'.s("Une fois l'émargement clos, plus personne ne signe la feuille.").'</p>';

			$h .= $form->submit(s("Contresigner et clore"), ['class' => 'btn btn-primary mt-1', 'data-confirm' => s("Clore l'émargement de cette date ?")]);

		$h .= $form->close();

		return new \Panel(
			id: 'panel-learning-signing-close',
			title: s("Contresigner et clore l'émargement"),
			subTitle: DateUi::getDays($eDate),
			body: $h,
			width: \Panel::SHORT
		);

	}

	/**
	 * La zone où l'on signe au doigt, que `LearningSignaturePad` (`signature.js`) remplit. Vide, elle montre
	 * le nom de la personne en écriture manuscrite : c'est la signature qui part si rien n'est tracé.
	 */
	public function getPad(\util\FormUi $form, string $name): string {

		\Asset::js('learning', 'signature.js');

		$h = '<div class="learning-signature-pad" data-signature-pad onrender="LearningSignaturePad.init()">';
			$h .= '<canvas></canvas>';
			$h .= '<div class="learning-signature-placeholder learning-signature-typed">'.encode($name).'</div>';
		$h .= '</div>';
		$h .= $form->hidden('strokes', '');
		$h .= '<div class="mt-1"><a class="btn btn-outline-secondary" data-signature-clear>'.s("Effacer").'</a></div>';

		return $h;

	}

	/**
	 * La page de signature du stagiaire, par son lien ou après son code : la demi-journée à signer et sa
	 * zone, puis ce qui reste à signer. Avant la première demi-journée, quand tout est signé, ou quand rien
	 * ne se signe plus en ligne, la page le dit.
	 */
	public function getSign(DateEnrollment $eDateEnrollment, \structure\Community $eCommunity, string $communityName, array $todo, ?string $slotKey): string {

		$eDate = $eDateEnrollment['date'];

		$h = '<div id="learning-public-signing">';

			$h .= '<h2 class="mb-1">'.encode($eDate['course']['name']).'</h2>';
			$h .= '<p class="util-annotation">'.DateUi::getDays($eDate).'</p>';

			if($slotKey === NULL) {
				$h .= $this->getSignEmpty($eDateEnrollment);
			} else {

				$slot = $eDate['slots'][$slotKey];

				$h .= $this->getSlotDeck($eDate, $slot);

				$form = new \util\FormUi();

				$h .= $form->openAjax(self::urlSign($eCommunity, $eDateEnrollment['signingToken']).'/:doSign', ['class' => 'learning-signing-form mt-1']);

					$h .= $form->hidden('slot', $slotKey);

					if(DateSignature::isEnded($slot)) {
						$h .= '<div class="util-block-info mb-1">'.s("Cette demi-journée est terminée. Votre signature sera notée comme un rattrapage, à l'heure où vous signez.").'</div>';
					}

					$h .= '<h3 class="mb-1">'.encode($eDateEnrollment->getSignerName()).'</h3>';
					$h .= $this->getPad($form, $eDateEnrollment->getSignerName());

					$h .= $form->submit(s("Signer"), ['class' => 'btn btn-primary btn-lg mt-1']);

					$h .= '<p class="util-annotation mt-1">'.s("Votre signature, son heure et votre appareil sont enregistrés sur la feuille d'émargement du réseau {value}.", encode($communityName)).'</p>';

				$h .= $form->close();

			}

			$h .= $this->getTodoOthers($eCommunity, $eDateEnrollment, $todo, $slotKey);

		$h .= '</div>';

		return $h;

	}

	protected function getSignEmpty(DateEnrollment $eDateEnrollment): string {

		$eDate = $eDateEnrollment['date'];
		$refusal = $eDateEnrollment->getSigningRefusal();

		if($refusal !== NULL) {
			return $this->getSignRefusal($refusal);
		}

		$slotsNext = $eDate->getSlotsUpcoming();

		if($slotsNext === []) {
			return '<div class="util-block-success mt-2"><h4>'.s("Toutes vos demi-journées sont signées").'</h4></div>';
		}

		$slotNext = reset($slotsNext);

		if(count($slotsNext) === count($eDate['slots'])) {
			return \main\DesignUi::getBlockEmpty(s("L'émargement sera ouvert dès que la formation commencera"), attributes: ['class' => 'mt-2']);
		}

		return \main\DesignUi::getBlockEmpty(s("Le prochain émargement sera ouvert le {day} à {time}", [
			'day' => mb_strtolower(DateUi::getDayName($slotNext['day']).' '.\util\DateUi::textual($slotNext['day'], \util\DateUi::DAY_MONTH)),
			'time' => \util\DateUi::textual($slotNext['startAt'], \util\DateUi::TIME_HOUR_MINUTE),
		]), attributes: ['class' => 'mt-2']);

	}

	/**
	 * Pourquoi rien ne se signe ici, d'après `getSigningRefusal()` de l'inscription ou de la date.
	 */
	protected function getSignRefusal(string $refusal): string {

		[$title, $text] = match($refusal) {
			'canceled' => [s("Cette formation est annulée"), ''],
			'unconfirmed' => [s("Votre inscription n'est plus confirmée"), s("Contactez l'organisateur de la formation.")],
			'paper' => [s("Vous signez votre présence à cette formation sur une feuille papier"), s("Vous n'avez rien à signer ici.")],
			'closed' => [s("L'émargement de cette formation est clos"), ''],
		};

		return \main\DesignUi::getBlockEmpty($title, $text, attributes: ['class' => 'mt-2']);

	}

	protected function getSlotDeck(Date $eDate, array $slot): string {

		$eDate->expects(['cDateSequence']);

		$place = NULL;

		foreach($eDate['cDateSequence'] as $eDateSequence) {

			if($eDateSequence['mode'] === DateSequence::ONSITE and $eDateSequence->getDay() === $slot['day'] and $eDateSequence['place'] !== NULL) {
				$place = $eDateSequence['place'];
			}

		}

		$hours = s("{start} à {end}", [
			'start' => \util\DateUi::textual($slot['startAt'], \util\DateUi::TIME_HOUR_MINUTE),
			'end' => \util\DateUi::textual($slot['endAt'], \util\DateUi::TIME_HOUR_MINUTE),
		]);

		return '<div class="util-deck mt-1">'.\main\DesignUi::getDeckHeadVisual(
			\util\DateUi::calendar($slot['day']),
			self::getSlotLabel($slot),
			more: '<div class="util-annotation">'.$hours.($place === NULL ? '' : ' · '.encode($place)).'</div>'
		).'</div>';

	}

	/**
	 * Les autres demi-journées à signer, chacune un lien vers sa zone.
	 */
	protected function getTodoOthers(\structure\Community $eCommunity, DateEnrollment $eDateEnrollment, array $todo, ?string $slotKey): string {

		unset($todo[$slotKey]);

		if($todo === []) {
			return '';
		}

		$h = '<div class="util-block-todo mt-2"><h4>'.s("Aussi à signer").'</h4><div class="util-record-actions util-discs">';

			foreach($todo as $key => $slot) {
				$h .= \main\DesignUi::getDiscLink(self::getSlotLabel($slot), 'pen', ['href' => self::urlSign($eCommunity, $eDateEnrollment['signingToken'], $key)]);
			}

		$h .= '</div></div>';

		return $h;

	}

	/**
	 * Après la signature : l'heure, la signature elle-même, et ce qui reste à signer.
	 */
	public function getSigned(DateSignature $eDateSignature, \structure\Community $eCommunity, DateEnrollment $eDateEnrollment, array $todo): string {

		$h = '<div id="learning-public-signing">';

			$h .= '<div class="util-block-success mt-2">';
				$h .= '<h4>'.s("Signé à {value}", \util\DateUi::textual($eDateSignature['signedAt'], \util\DateUi::TIME_HOUR_MINUTE)).'</h4>';
				$h .= self::getSvg($eDateSignature, 'learning-signature-large');
			$h .= '</div>';

			if($eDateEnrollment['date']->getSlotsUpcoming() !== []) {
				$h .= '<p class="util-annotation mt-1">'.s("Vous pourrez utiliser le même lien pour les autres demi-journées de cette formation.").'</p>';
			}

			$h .= $this->getTodoOthers($eCommunity, $eDateEnrollment, $todo, NULL);

		$h .= '</div>';

		return $h;

	}

	/**
	 * Après le QR code de la salle : le nom et le code reçu par e-mail. Aucun nom de la date n'est proposé,
	 * pour que la page ne montre personne à qui la trouve.
	 */
	public function getIdentify(Date $eDate, \structure\Community $eCommunity, string $communityName): string {

		$form = new \util\FormUi();

		$h = '<div id="learning-public-signing">';

			$h .= '<h2 class="mb-1">'.encode($eDate['course']['name']).'</h2>';
			$h .= '<p class="util-annotation">'.DateUi::getDays($eDate).'</p>';

			$refusal = $eDate->getSigningRefusal();

			if($refusal !== NULL) {
				$h .= $this->getSignRefusal($refusal);
			} else {

				$h .= $form->openAjax(self::urlIdentify($eCommunity, $eDate).'/:doIdentify', ['class' => 'mt-2', 'autocomplete' => 'off']);

					$h .= $form->group(s("Votre nom"), $form->text('name', '', ['autocomplete' => 'family-name']), ['data-wrapper' => 'name']);
					$h .= $form->group(
						s("Votre code"),
						$form->text('code', '', ['inputmode' => 'numeric', 'maxlength' => 4, 'pattern' => '[0-9]*', 'placeholder' => s("4 chiffres")]).'<div class="util-annotation">'.s("Reçu dans l'e-mail du réseau {value}", encode($communityName)).'</div>',
						['data-wrapper' => 'code']
					);

					$h .= $form->group(content: $form->submit(s("Passer à la signature"), ['class' => 'btn btn-primary btn-lg']));

				$h .= $form->close();

			}

		$h .= '</div>';

		return $h;

	}

	/**
	 * Un bouton par demi-journée que la personne peut signer (`signingTodo`), sur la page de l'inscription et
	 * dans Mes formations. Une demi-journée de `$day`, le jour que la carte montre déjà, ne le redit pas.
	 * Entre plusieurs, celle qui est ouverte prend le bouton principal, la première à défaut, et les autres le contour.
	 */
	public static function getSignButtons(DateEnrollment $eDateEnrollment, \structure\Community $eCommunity, ?string $day): string {

		$todo = $eDateEnrollment['signingTodo'];
		$main = array_find_key($todo, fn(array $slot) => DateSignature::isOpen($slot)) ?? array_key_first($todo);

		$h = '';

		foreach($todo as $key => $slot) {

			$class = ($key === $main) ? 'btn-primary' : 'btn-outline-primary';

			$h .= '<a href="'.self::urlSign($eCommunity, $eDateEnrollment['signingToken'], $key).'" class="btn '.$class.'">'.\Asset::icon('pen').' '.self::getSignLabel($slot, $day).'</a>';

		}

		return $h;

	}

	private static function getSignLabel(array $slot, ?string $day): string {

		if($slot['day'] === $day) {
			return match($slot['half']) {
				DateSignature::MORNING => s("Signer le matin"),
				DateSignature::AFTERNOON => s("Signer l'après-midi"),
			};
		}

		$value = mb_strtolower(DateUi::getDayName($slot['day'])).' '.\util\DateUi::textual($slot['day'], \util\DateUi::DAY_MONTH);

		return match($slot['half']) {
			DateSignature::MORNING => s("Signer le matin du {value}", $value),
			DateSignature::AFTERNOON => s("Signer l'après-midi du {value}", $value),
		};

	}

	/**
	 * Ce que la personne a signé de ce jour, et ce qu'elle y signera plus tard, à l'heure où la demi-journée
	 * s'ouvre. Rien tant qu'elle n'a rien signé ce jour-là, ni sur une date qui ne se signe pas en ligne, où
	 * `slots` et `signatures` ne sont pas posés (`DateSignatureLib::fillTodo()`).
	 */
	public static function getDaySigned(DateEnrollment $eDateEnrollment, string $day): string {

		$eDate = $eDateEnrollment['date'];

		if(
			$eDateEnrollment['signingToken'] === NULL or
			$eDate->acceptSign() === FALSE
		) {
			return '';
		}

		$texts = [];

		foreach($eDate['slots'] as $key => $slot) {

			if($slot['day'] !== $day) {
				continue;
			}

			if(isset($eDateEnrollment['signatures'][$key])) {

				$texts[] = match($slot['half']) {
					DateSignature::MORNING => s("Matin signé."),
					DateSignature::AFTERNOON => s("Après-midi signé."),
				};

			} else if(
				$texts !== [] and
				DateSignature::isStarted($slot) === FALSE
			) {
				// Le matin est signé : il ne reste que l'après-midi à venir
				$texts[] = s("Après-midi à signer à partir de {value}.", \util\DateUi::textual($slot['startAt'], \util\DateUi::TIME_HOUR_MINUTE));
			}

		}

		return ($texts === []) ? '' : \Asset::icon('check-circle-fill', ['class' => 'color-success']).' '.implode(' ', $texts);

	}

	/**
	 * L'e-mail du lien de signature : le bouton mène à la page où l'on signe, le code sert après le QR code
	 * de la salle.
	 */
	public function getLinkMail(DateEnrollment $eDateEnrollment, \structure\Community $eCommunity, \structure\Structure $eStructureCommunity): array {

		$eDate = $eDateEnrollment['date'];
		$eCourse = $eDate['course'];

		$firstName = $eDateEnrollment->getFirstName();

		return \main\MailSoftwareUi::format(
			s("Émargement de la formation « {course} »", ['course' => $eCourse['name']]),
			heroTitle: ($firstName === NULL) ? s("Bonjour,") : s("Bonjour {value},", encode($firstName)),
			heroText: s("Pendant la formation « {course} », vous signez chaque demi-journée sur votre téléphone, depuis le lien ci-dessous.", ['course' => encode($eCourse['name'])]),
			buttonLabel: s("Signer"),
			buttonUrl: self::urlSign($eCommunity, $eDateEnrollment['signingToken']),
			contentAfter: '<p>'.s("Vous pouvez aussi scanner le QR code affiché dans la salle, puis donner votre nom et ce code : <b>{code}</b>.", ['code' => encode($eDateEnrollment['signingCode'])]).'</p>'
				.'<p>'.s("Le lien est personnel, ne le transmettez pas. {value}", encode($eStructureCommunity['name'])).'</p>',
		);

	}

	public static function p(string $property): \PropertyDescriber {

		$d = DateSignature::model()->describer($property, [
			'reason' => s("Raison"),
			'via' => s("Voie"),
		]);

		switch($property) {

			case 'reason' :
				$d->placeholder = s("Par exemple : téléphone sans batterie");
				break;

			case 'via' :
				$d->values = [
					DateSignature::LINK => s("Lien personnel"),
					DateSignature::CODE => s("Nom et code"),
					DateSignature::DEVICE => s("Appareil de l'encadrement"),
					DateSignature::SUPERVISOR => s("Contresignature"),
				];
				break;

		}

		return $d;

	}

}
?>
