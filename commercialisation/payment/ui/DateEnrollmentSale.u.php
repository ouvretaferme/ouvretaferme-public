<?php
namespace payment;

class DateEnrollmentSaleUi {

	/**
	 * L'étape « Facturation » d'une place qu'une autre structure que le réseau vend
	 * (`DateEnrollmentSaleLib::getPaymentUrl()`). L'adresse de retour après le paiement suit l'étape, que
	 * l'arrivée contrôle par `Lime::isSameSite()`.
	 */
	public static function urlBilling(\learning\DateEnrollment $eDateEnrollment, ?string $redirectUrl): string {
		return '/paiement/facturation?'.http_build_query(['token' => $eDateEnrollment['token']] + ($redirectUrl === NULL ? [] : ['redirect' => $redirectUrl]));
	}

	/**
	 * L'étape « Facturation » : la facture de la place s'adresse à la personne ou à une entreprise, dont les
	 * champs ne s'ouvrent que dans la tuile choisie. Une entreprise se propose d'abord par la structure au nom
	 * de laquelle la personne s'inscrit, ou par la fiche que le vendeur tient déjà à son SIRET
	 * (`DateEnrollmentSaleLib::getBillingCustomer()`), avec l'adresse électronique que l'annuaire donne pour ce SIRET.
	 */
	public function getBilling(\learning\DateEnrollment $eDateEnrollment, \selling\Customer $eCustomer, ?string $redirectUrl): string {

		\Asset::css('main', 'onboarding.css');

		$pro = (
			$eDateEnrollment['structure']->notEmpty() or
			$eDateEnrollment['structureName'] !== NULL
		);

		$form = new \util\FormUi();

		$h = '<div class="util-block" style="max-width: 600px; margin: auto;">';

			$h .= '<h2>'.s("Facturation").'</h2>';

			$h .= $form->openAjax('/paiement/facturation:doBill');

				$h .= $form->hidden('token', $eDateEnrollment['token']);

				if($redirectUrl !== NULL) {
					$h .= $form->hidden('redirect', $redirectUrl);
				}

				$fields = $form->dynamicGroup($eCustomer, 'commercialName*', function(\PropertyDescriber $d) {
					$d->label = s("Raison sociale");
				});
				// Sans la recherche par SIRET de la fiche d'un client, dont le texte s'adresse au vendeur. Les champs marqués
				// sont exigés par l'envoi (`DateEnrollmentSaleLib::bill()`) et non par le navigateur, qui bloquerait le choix à titre personnel
				$fields .= $form->dynamicGroup($eCustomer, 'siret*', function(\PropertyDescriber $d) {
					$d->label = s("SIRET");
					$d->labelAfter = '';
					$d->after = '';
					unset($d->attributes['oninput'], $d->attributes['data-siret-scope']);
				});
				$fields .= $form->addressGroup(s("Adresse de facturation").\util\FormUi::asterisk(), 'invoice', $eCustomer);
				$fields .= $form->dynamicGroup($eCustomer, 'electronicAddress', function(\PropertyDescriber $d) use($eCustomer) {
					$d->labelAfter = '';
					if($eCustomer['electronicAddressDirectory'] !== NULL) {
						$d->default = fn() => $eCustomer['electronicAddressDirectory'];
					}
				});

				$billed = ($eCustomer['siret'] === NULL)
					? NULL
					: s("La facture sera adressée à {name} · SIRET {siret}.", ['name' => encode($eCustomer['commercialName']), 'siret' => encode($eCustomer['siret'])]);

				$h .= '<div class="onboarding-tiles">';
					$h .= $form->radios('category', [\selling\Customer::PRIVATE => \selling\Customer::PRIVATE, \selling\Customer::PRO => \selling\Customer::PRO], $pro ? \selling\Customer::PRO : \selling\Customer::PRIVATE, [
						'required' => TRUE,
						'callbackRadioContent' => fn(string $category) => match($category) {
							\selling\Customer::PRIVATE => \main\DesignUi::getOnboardingTile(s("À titre personnel"), s("La facture sera adressée à {name}.", ['name' => $eDateEnrollment->getName()])),
							\selling\Customer::PRO => \main\DesignUi::getOnboardingTile(s("Au titre d'une entreprise"), $billed, $fields),
						}
					]);
				$h .= '</div>';

				$h .= '<div class="mt-2">'.$form->submit(s("Payer {value}", \util\TextUi::money($eDateEnrollment['paymentAmount'])), ['class' => 'btn btn-primary btn-lg']).'</div>';

			$h .= $form->close();

		$h .= '</div>';

		return $h;

	}

	/**
	 * Ce que la page de paiement de Stripe nomme pour une place : la formation et sa date, que le
	 * stagiaire reconnait, plutôt que le numéro de la vente, qu'il n'a jamais vu.
	 */
	public static function getStripeName(\learning\Date $eDate): string {

		$eDate->expects(['startAt', 'endAt', 'course' => ['name']]);

		return s("{course} · {days}", [
			'course' => $eDate['course']['name'],
			'days' => \learning\DateUi::getDays($eDate),
		]);

	}

	/**
	 * Au réseau, à la place de l'e-mail d'un paiement ordinaire (`LinkUi::getPaymentReceivedEmail()`),
	 * quand une personne vient de régler sa place par un lien (`LinkLib::getStructureEmail()`),
	 * en s'inscrivant ou par le lien que l'équipe lui a envoyé. L'inscription se dit dans son état
	 * après le paiement, et la vente reste à un clic quand elle est au réseau. Une place confirmée au-delà des places de la
	 * date (`$over`), seule à appeler un geste du réseau, prend l'objet et le titre ; une ligne
	 * annulée que le paiement confirme de nouveau (`$reactivated`) le dit dans le titre et le fait
	 * « Inscription ». Les deux ne valent que pour une place confirmée, `LinkLib::getDateEnrollmentPaid()` en juge.
	 */
	public static function getPaidCommunityMail(\learning\DateEnrollment $eDateEnrollment, Link $eLink, bool $reactivated = FALSE, bool $over = FALSE): array {

		$eDate = $eDateEnrollment['date'];
		$eCourse = $eDate['course'];
		$eSale = $eLink['sale'];

		$values = [
			'name' => $eDateEnrollment->getName(),
			'course' => encode($eCourse['name']),
		];

		$facts = [];

		if($over) {
			$facts[s("Places")] = s("{taken} sur {seats}", $eDate->extracts(['taken', 'seats']));
		}

		$facts[s("Date")] = \learning\DateUi::getDays($eDate);

		if($reactivated) {
			$facts[s("Inscription")] = s("Confirmée de nouveau");
		} else {
			$facts[s("Inscription")] = \learning\DateEnrollmentUi::p('status')->values[$eDateEnrollment['status']];
		}

		$facts[s("Montant réglé")] = \util\TextUi::money($eLink['amountIncludingVat']);
		// La vente d'une structure qui vend les places du réseau (`DateEnrollmentSaleLib::getSeller()`) ne s'ouvre pas depuis le réseau : son numéro reste, sans lien
		if($eLink['structure']->is($eCourse['community'])) {
			$facts[s("Vente")] = s("<link>n°{value}</link>", [
				'value' => encode($eSale['document']),
				'link' => \main\MailSoftwareUi::linkTag(\Lime::getUrl().\selling\SaleUi::url($eSale)),
			]);
		} else {
			$facts[s("Vente")] = s("n°{value}", encode($eSale['document']));
		}

		if($over) {
			$subject = s("{taken} places prises sur {seats} pour « {course} » {day}", $eDate->extracts(['taken', 'seats']) + [
				'course' => $eCourse['name'],
				'day' => \learning\DateEnrollmentUi::getDayOn($eDateEnrollment),
			]);
			$heroTitle = s("Inscription confirmée au-delà des places");
		} else {
			$subject = s("{name} a réglé sa place pour « {course} »", ['name' => decode($values['name']), 'course' => $eCourse['name']]);
			$heroTitle = $reactivated ? s("Inscription confirmée de nouveau") : s("Place réglée");
		}

		return \main\MailSoftwareUi::format(
			$subject,
			heroTitle: $heroTitle,
			heroText: s("{name} a réglé sa place à la formation « {course} » par {partner}.", $values + ['partner' => LinkUi::p('partner')->values[$eLink['partner']]]),
			facts: $facts,
			buttonLabel: s("Voir les inscrits"),
			buttonUrl: \Lime::getUrl().\learning\DateEnrollmentUi::urlList($eDate)
		);

	}

	/**
	 * Le retour de Stripe sur une place de formation : un titre qui dit l'état, ce qui est parti et ce
	 * qui arrive ensuite, centrés comme la confirmation d'un achat en ligne, puis la carte de la date.
	 * Avant l'avis de paiement, la page dit qu'il n'est pas encore confirmé et interroge son état
	 * (`LinkUi::getPending()`) jusqu'à le recevoir ou jusqu'au délai de `PaymentLink`. Une
	 * place confirmée annonce l'e-mail s'il est parti, le rappel d'avant la date s'il partira
	 * (`remindAhead`), et, sans e-mail, le compte où se connecter quand l'adresse en a un
	 * (`accountExists`), ce que la page pose. Tout autre paiement reçu se dit seulement transmis au
	 * réseau. Une fois le paiement reçu, un bouton mène aux formations du réseau ; avant, seul son nom
	 * y mène, pour ne pas détourner de l'attente.
	 *
	 * L'adresse de retour reste ouverte à qui la tient tant que le lien est payé, rien ne la fermant.
	 * Elle montre le statut de la ligne, le lieu des séances, l'adresse où part l'e-mail, celle du
	 * compte pour une inscription liée à un compte et non celle du paiement, et, sur la carte du
	 * compte, qu'un compte existe à cette adresse. Jamais le nom, le jeton ni le lien de visio
	 * (`getLine()` sans la ligne). La redirection de connexion est construite ici, contrôlée à
	 * l'arrivée par `Lime::isSameSite()`.
	 */
	public function getPublic(Link $eLink, DateEnrollmentSale $eDateEnrollmentSale, \structure\Community $eCommunity): string {

		$eDateEnrollment = $eDateEnrollmentSale['dateEnrollment'];
		$eDate = $eDateEnrollment['date'];
		$paid = ($eLink['status'] === Link::PAID);

		// Le réseau de la formation, et non la structure de la vente, qui peut en vendre les places (`DateEnrollmentSaleLib::getSeller()`)
		$community = encode($eDate['course']['community']['name']);
		$urlList = \learning\DatePublicUi::urlList($eCommunity);
		$back = '<a href="'.$urlList.'" class="btn btn-outline-primary">'.\Asset::icon('arrow-left').' '.s("Voir les formations du réseau").'</a>';
		$band = '';
		$next = '';
		$after = '';

		$icon = \Asset::icon('check-lg');
		$success = FALSE;
		$pending = '';

		if($paid === FALSE) {

			$pending = new LinkUi()->getPending(
				$eLink,
				s("Votre paiement n'a pas encore été confirmé par Stripe"),
				s("Vous verrez ici votre place réservée dès que Stripe aura répondu. Ne retentez pas un paiement pour le moment."),
				s("Actualisez la page dans quelques minutes et ne retentez pas un paiement pour le moment.")
			);

		} else if($eDate['status'] === \learning\Date::CANCELED) {

			$icon = \Asset::icon('exclamation-circle');
			$title = s("Paiement reçu, date annulée");
			$text = '<p>'.s("Cette date n'a plus lieu, et le réseau {community} est prévenu de votre paiement.", ['community' => $community]).'</p>';
			$next = $back;
			$band = '<div class="util-deck-band util-deck-band-state">'.s("Annulée").'</div>';

		} else if($eDateEnrollment['status'] === \learning\DateEnrollment::CONFIRMED) {

			$success = TRUE;
			$title = s("Votre inscription est confirmée");

			$lines = [];

			if($eDateEnrollment['mailedAt'] !== NULL) {

				$email = $eDateEnrollment->getEmail();

				$lines[] = ($email === NULL)
					? s("Votre paiement est reçu et vous avez reçu un e-mail de confirmation.")
					: s("Votre paiement est reçu et vous avez reçu un e-mail de confirmation à {email}.", ['email' => '<b class="text-break">'.encode($email).'</b>']);

			} else {

				$lines[] = s("Votre paiement est reçu.");

				if(
					$eDateEnrollment['accountExists'] and
					$eDateEnrollment->getEmail() !== NULL
				) {
					$after = $this->getAccountCard($eDateEnrollment, $eCommunity);
				}

			}

			if($eDateEnrollment['remindAhead']) {
				$lines[] = \learning\DateEnrollmentUi::getRemindAhead();
			}

			if($eDateEnrollment['levelAsked']) {
				$after .= \learning\DatePublicUi::getLevelAsked($eDateEnrollment, '/reseau/'.$eCommunity['fqn'].'/formations/'.$eDate['id']);
			}

			$text = '<p>'.implode('<br/>', $lines).'</p>';
			$next = $back;

		} else {

			$title = s("Paiement reçu");
			$text = '<p>'.s("Le réseau {community} est prévenu de votre paiement.", ['community' => $community]).'</p>';
			$next = $back;

		}

		// La confirmation d'un achat en ligne : l'état centré en tête de la colonne, puis ce qui a été acheté
		$h = '<div class="util-page-public util-stack mt-4">';

			if($paid) {
				$h .= '<div class="text-center">';
					$h .= '<h2'.($success ? ' class="color-success"' : '').'>'.$icon.' '.$title.'</h2>';
					$h .= $text;
				$h .= '</div>';
			} else {
				$h .= $pending;
			}

			$h .= '<div class="util-deck">';
				$h .= \main\DesignUi::getDeckHeadVisual(
					\util\DateUi::calendar($eDate['startAt']),
					encode($eDate['course']['name']),
					\learning\DateUi::getDays($eDate).'<br/>'.\learning\DateUi::getLine($eDate),
					more: '<div class="util-deck-figures">'.\main\DesignUi::getDeckFigure(s("Réseau"), '<a href="'.$urlList.'">'.$community.'</a>').\main\DesignUi::getDeckFigure($paid ? s("Montant réglé") : s("Montant"), \util\TextUi::money($eLink['amountIncludingVat'])).'</div>'
				);
				$h .= $band;
			$h .= '</div>';

			$h .= $after;
			$h .= ($next === '') ? '' : '<div class="text-center">'.$next.'</div>';

		$h .= '</div>';

		return $h;

	}

	/**
	 * Le compte qui existe à l'adresse d'une place payée sans e-mail : s'y connecter mène à la date
	 * publique, où l'inscription se voit, par l'adresse de connexion des dates publiques. La carte
	 * du formulaire (`DatePublicUi::getAccountCard()`) parle d'une inscription à reprendre et des
	 * leçons qui s'ouvriront à la confirmation ; celle-ci suit une place déjà payée et confirmée.
	 */
	protected function getAccountCard(\learning\DateEnrollment $eDateEnrollment, \structure\Community $eCommunity): string {

		$h = '<p>'.s("Connectez-vous avec l'adresse {email} pour voir votre inscription.", ['email' => '<b class="text-break">'.encode($eDateEnrollment->getEmail()).'</b>']).'</p>';
		$h .= '<a href="'.\learning\DatePublicUi::urlLogin($eCommunity, $eDateEnrollment['date']).'" class="btn btn-outline-primary">'.s("Voir mon inscription").'</a>';

		return \main\DesignUi::getAccentCard('info', NULL, s("Vous avez déjà un compte"), $h, margin: '');

	}

	/**
	 * La fiche d'une vente de place, vue par le réseau qui l'encaisse : qui l'a payée, pour quelle date,
	 * et son règlement, que la boite permet de corriger. Le client se lit sans lien, sa fiche étant un
	 * écran de ferme. La date mène à ses inscrits. La boite n'a ni le bouton du remboursement ni le TPE
	 * de `SaleUi::getPayment()` : un remboursement appelle un avoir, que l'article d'une place, sans
	 * produit, ne permet pas, et un réseau n'a pas de TPE. Pour la même raison, le badge de Stripe dit ce
	 * qui est rendu ou perdu sans réclamer d'avoir.
	 */
	public function getSalePresentation(\selling\Sale $eSale, DateEnrollmentSale $eDateEnrollmentSale): string {

		$h = '<div class="sale-presentation util-block stick-xs">';
			$h .= '<dl class="util-presentation util-presentation-2">';

				$h .= '<dt>'.s("Client").'</dt>';
				$h .= '<dd>'.encode($eSale['customer']->getName()).'</dd>';

				if($eDateEnrollmentSale->notEmpty()) {

					$eDate = $eDateEnrollmentSale['dateEnrollment']['date'];

					$h .= '<dt>'.s("Formation").'</dt>';
					$h .= '<dd>'.encode($eDate['course']['name']).'</dd>';

					$h .= '<dt>'.s("Date").'</dt>';
					$h .= '<dd><a href="'.\learning\DateEnrollmentUi::urlList($eDate).'">'.\learning\DateUi::getDays($eDate).'</a></dd>';

				}

				if($eSale['invoice']->empty()) {
					$payment = PaymentTransactionUi::getPaymentBox($eSale, optimize: TRUE, afterStatus: OnlineRefundUi::getBadge($eSale, alert: FALSE));
				} else {
					$payment = PaymentTransactionUi::getPaymentBox($eSale['invoice'], optimize: TRUE, afterStatus: OnlineRefundUi::getBadge($eSale['invoice'], alert: FALSE), isGrouped: count($eSale['invoice']['sales']) > 1);
				}

				// Une inscription annulée sans règlement, ou que le lecteur ne règle pas, n'a rien à dire sous ce libellé
				if($payment !== '') {
					$h .= '<dt>'.s("Mode de règlement").'</dt>';
					$h .= '<dd>'.$payment.'</dd>';
				}

			$h .= '</dl>';
		$h .= '</div>';

		return $h;

	}

	/**
	 * Au réseau, un paiement arrivé pour une ligne partie payer qu'il ne fait pas entrer
	 * (`DateEnrollmentSaleLib::synchronize()`) : la ligne ne paraît pas dans la liste des inscrits,
	 * l'e-mail mène à la vente. L'objet ne porte pas le nom, saisi sur la page publique.
	 */
	public static function getPayingUnmatchedMail(\learning\DateEnrollment $eDateEnrollment, \selling\Sale $eSale): array {

		$eDate = $eDateEnrollment['date'];
		$eCourse = $eDate['course'];

		return \main\MailSoftwareUi::format(
			s("Paiement à vérifier pour « {value} »", $eCourse['name']),
			heroTitle: s("Paiement à vérifier"),
			heroText: s("Un paiement est arrivé pour {name}, qui n'avait pas terminé son inscription à la formation « {course} ». Son inscription reste hors de la liste des inscrits. Vérifiez la vente.", [
				'name' => $eDateEnrollment->getName(),
				'course' => encode($eCourse['name']),
			]),
			facts: [
				s("Date") => \learning\DateUi::getDays($eDate),
			],
			buttonLabel: s("Voir la vente"),
			buttonUrl: \Lime::getUrl().\selling\SaleUi::url($eSale)
		);

	}

	/**
	 * Au salon des formations de l'équipe, un paiement reçu pour une place (`DateEnrollmentSaleLib::announce()`).
	 * Le salon est chez un tiers : ni la personne ni une structure n'y sont nommées, les liens mènent à elles.
	 * Un paiement qui ne règle pas la place (`$paid` faux) ou dont l'inscription n'est pas confirmée (`$taken` faux)
	 * mène aussi à la vente : une ligne restée partie payer ne paraît pas dans la liste des inscrits. Le numéro de la
	 * vente, qui dit combien le vendeur en a faites, ne s'écrit pas.
	 *
	 * @return array{0: string, 1: array} contenu et blocs enrichis, au format de `\communication\TeamChannelLib::send()`
	 */
	public static function getPaymentAnnounce(\learning\Date $eDate, \selling\Sale $eSale, bool $paid, bool $taken): array {

		$fields = [
			['name' => s("Date"), 'value' => \learning\DateUi::getDays($eDate), 'inline' => TRUE],
			['name' => s("Montant réglé"), 'value' => \util\TextUi::money($eSale['paymentAmount']), 'inline' => TRUE],
		];

		$unmatched = ($paid === FALSE or $taken === FALSE);

		if($unmatched) {
			$content = '🎓 '.s("Nouveau paiement pour une formation")."\n";
			$content .= $paid ?
				s("L'inscription n'est pas confirmée, vérifiez-la ainsi que la vente.") :
				s("Le montant réglé n'est pas le prix de la place, vérifiez la vente et l'inscription.");
			$fields[] = ['name' => s("Vente"), 'value' => '['.s("Voir la vente").']('.\Lime::getUrl().\selling\SaleUi::url($eSale).')', 'inline' => TRUE];
		} else {
			$content = '🎓 '.s("Nouvelle inscription réglée pour une formation");
		}

		return [
			$content,
			[[
				'title' => $eDate['course']['name'],
				'url' => \Lime::getUrl().\learning\DateEnrollmentUi::urlList($eDate),
				'color' => $unmatched ? 15105570 : 5763719,
				'fields' => $fields,
			]],
		];

	}

}
?>
