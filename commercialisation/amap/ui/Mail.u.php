<?php
namespace amap;

/**
 * Les trois courriels que les permanences font partir : le rappel à l'inscrit, l'alerte au bureau et
 * l'annonce d'un désistement tardif. Et les deux d'une souscription signée : l'accusé à l'adhérent,
 * au nom du producteur, et la copie au producteur, au nom du logiciel. Et celui qui annonce à un
 * producteur de nouvelles distributions, au nom de l'AMAP. Et les trois d'un changement de
 * formule : la demande au producteur, au nom du logiciel, puis son accord ou son refus à l'adhérent,
 * au nom du producteur. Et le contenu du panier annoncé par le producteur, à l'adhérent, au nom de
 * l'AMAP (G9-31). Et ceux du retrait d'un adhérent : la demande d'annulation au producteur, au nom du
 * logiciel, l'annonce à l'adhérent, au nom de l'AMAP, puis, quand le bureau déduit les paniers malgré
 * le refus du producteur, l'annonce à l'adhérent et au producteur, au nom de l'AMAP.
 * Et ceux de l'annulation d'une distribution par le bureau : aux adhérents et aux producteurs qui
 * y avaient des paniers quand il choisit de les prévenir, et toujours aux inscrits de ses
 * permanences, au nom de l'AMAP.
 *
 * Le texte vit ici et non dans les Libs qui l'envoient, parce qu'il est de la présentation : `s()` et
 * `p()` n'ont pas leur place dans un `.l.php`, et `framework/dev/test/LayerSentinel.t.php` le
 * contrôle. Symétriquement, cette classe n'appelle aucun `*Lib` : la distribution arrive déjà garnie
 * de son point de retrait, posé par la passe qui l'a lue.
 *
 * **Le destinataire décide du gabarit**, et non le lot. C'est la règle que `shop/ui/Mail.u.php` tient
 * sur ses dix envois : gabarit du logiciel quand la structure est destinataire (`:46`, `:85`, `:375`,
 * `:401`), gabarit de la structure quand c'est son client (`:171`, `:207`, `:243`, `:298`, `:323`,
 * `:357`). Ici, le rappel et le désistement vont aux adhérents, donc l'AMAP leur parle en son nom
 * (`\main\MailStructureUi`) ; l'alerte va au bureau, qui est l'utilisateur du logiciel, donc le logiciel
 * lui parle au sien (`\main\MailSoftwareUi`). Ce modèle ne dit rien du pied : les quatre envois de
 * `shop` à la structure passent tous `footer: FALSE`. Le pied de l'alerte vient de ce que
 * `\main\MailSoftwareUi` en dit (`SoftwareAi.u.php:16-18`), la documentation et la foire aux questions
 * s'adressant aux utilisateurs du logiciel, ce qu'un bureau est.
 *
 * Les deux courriels du collectif portent chacun leur raison en note de pied, par l'argument `after`
 * de `formatRows()`, et ces deux phrases ne se factorisent **pas** : le rappel va à la personne
 * inscrite, l'annonce du désistement à tout le collectif, et « vous êtes inscrit·e à une permanence »
 * serait faux pour la seconde. Un pied commun paraîtrait propre et rendrait un des deux mensonger.
 *
 * `formatRows()` sert plutôt que `format()` parce que les deux courriels du collectif portent un bloc
 * de faits et un bouton : `format()` passe son corps à `nl2br()` dans une cellule unique, où ni l'un
 * ni l'autre ne peuvent tenir sans châssis écrit à la main.
 */
class MailUi {

	/**
	 * Le rappel à une personne inscrite, quelques jours avant sa permanence.
	 *
	 * Il dit de répondre à l'e-mail plutôt que de renvoyer au seul bouton : le rappel peut partir
	 * **après** la fermeture des inscriptions, quand `dutyRemindDays` est plus petit que
	 * `dutySignupDays`, et la page ne montre alors plus qu'une lecture. La réponse arrive au bureau,
	 * qui est le `setReplyTo` de l'envoi.
	 *
	 * Le texte salue l'inscrit, comme les autres rappels : chaque inscrit reçoit sa propre copie du poste.
	 */
	public static function getDutyRemindMail(Duty $eDuty, \mail\Customize $eCustomize): array {

		$footer = s("Vous recevez ce message parce que vous tenez une permanence.");

		return self::getCustomizedRemindMail(Configuration::CUSTOMIZE_REMIND_DUTY, $eDuty, $eCustomize, $footer);

	}

	/**
	 * L'alerte au bureau quand une distribution approche avec des postes vides. Un seul courriel par
	 * distribution, à l'adresse légale du collectif.
	 *
	 * Les postes à pourvoir sont une liste et non des entrées de faits : deux postes d'une même date
	 * peuvent porter le même nom, et une clé de tableau ne se répète pas.
	 *
	 * Le pied dit où éteindre l'alerte, sur le modèle de `quotation\MailUi::getMonthlyMail()` : le
	 * réglage se cherche là où l'envoi agace. Sans lui, un délai qui se laisse vider passerait pour un
	 * principe.
	 *
	 * Seul des trois à ne pas porter la ligne « vous recevez ce message parce que… » de la maquette :
	 * elle mettait le nom de l'AMAP devant une phrase adressée à son bureau, alors que l'expéditeur
	 * est le logiciel, qui dit déjà qui il est dans son pied.
	 *
	 * D'où la ligne de faits « AMAP », qu'aucun des deux autres ne porte : eux nomment l'AMAP dans
	 * leur en-tête et dans leur note de pied, alors qu'ici l'en-tête est celui du logiciel et que
	 * l'envoi ne pose pas de `setFromName`. Sans elle, un bureau qui suit plusieurs collectifs ouvre le
	 * lien pour savoir duquel on lui parle.
	 */
	public static function getDutyAlertMail(Configuration $eConfiguration, Distribution $eDistribution): array {

		$eStructure = $eConfiguration['amap'];

		$date = self::getDate($eDistribution);
		$unstaffed = $eDistribution['unstaffed'];

		$lines = [];

		foreach($eDistribution['cDuty'] as $eDuty) {

			if($eDuty['free'] <= 0) {
				continue;
			}

			$lines[] = p("Il manque {value} personne sur {places} au poste {duty}", "Il manque {value} personnes sur {places} au poste {duty}", $eDuty['free'], [
				'places' => $eDuty['places'],
				'duty' => encode($eDuty['name'])
			]);

		}

		$content = '<p>'.s("Bonjour,").'</p>';
		$content .= '<p>'.p("La distribution du {date} approche et un poste de permanence n'est pas pourvu.", "La distribution du {date} approche et {value} postes de permanence ne sont pas pourvus.", $unstaffed, ['date' => $date]).'</p>';
		$content .= '<p><b>'.s("Les postes à pourvoir").'</b><br/>'.implode('<br/>', $lines).'</p>';

		$facts = [s("AMAP") => encode($eStructure['name'])] + array_column(self::getFacts($eDistribution), 1, 0);

		return \main\MailSoftwareUi::format(
			p("Un poste de permanence non pourvu pour le {date}", "{value} postes de permanence non pourvus pour le {date}", $unstaffed, ['date' => $date]),
			$content,
			facts: $facts,
			buttonLabel: s("Ouvrir les permanences"),
			buttonUrl: \Lime::getUrl().DutyUi::urlList($eStructure),
			asideTitle: s("Cet e-mail arrive trop tôt ?"),
			asideText: s("Modifiez le délai dans les <settings>paramètres des permanences</settings>. Laissez le champ vide pour ne plus recevoir cette alerte.", [
				'settings' => \main\MailSoftwareUi::linkTag(\Lime::getUrl().ConfigurationUi::urlDuty($eStructure))
			])
		);

	}

	/**
	 * Le récapitulatif de la veille, au bureau d'une AMAP sans boutique en ligne, dans le gabarit du
	 * logiciel comme l'alerte : sans boutique, aucune commande n'arrive en dehors des contrats, et une
	 * commande par date devient une vente de la distribution comme un panier. Le texte ne parle donc
	 * que des ventes nées pour la distribution et des produits à distribuer.
	 */
	public static function getEveMail(Distribution $eDistribution, \shop\Date $eShopDate, array $sales, \Collection $cItem): array {

		$eStructure = $eShopDate['structure'];

		$arguments = ['date' => \util\DateUi::numeric($eShopDate['deliveryDate'])];

		$content = '<p>'.s("Bonjour,").'</p>';
		$content .= '<p>'.p("La distribution du {date} compte {value} vente de vos producteurs.", "La distribution du {date} compte {value} ventes de vos producteurs.", $sales['number'], $arguments).'</p>';

		$after = '<p><b>'.s("Les produits à distribuer").'</b><br/>'.nl2br(\mail\CustomizeUi::getShopProducts($cItem)).'</p>';

		return \main\MailSoftwareUi::format(
			p("{value} vente pour la distribution du {date}", "{value} ventes pour la distribution du {date}", $sales['number'], $arguments),
			$content,
			facts: [
				s("AMAP") => encode($eStructure['name']),
			],
			buttonLabel: s("Ouvrir la feuille de distribution"),
			buttonUrl: \Lime::getUrl().SheetUi::url($eDistribution),
			contentAfter: $after,
			footer: FALSE
		);

	}

	/**
	 * Le poste qu'un désistement libère alors que les inscriptions sont closes, annoncé au bureau et à
	 * tout le collectif.
	 *
	 * La personne qui se désiste n'est pas nommée : le fait est le poste libre, et le coût de l'erreur
	 * serait un adhérent désigné devant tout le collectif. Un seul texte pour les deux destinataires,
	 * le `setReplyTo` étant l'adresse du bureau dans les deux cas.
	 */
	public static function getDutyWithdrawalMail(Configuration $eConfiguration, Duty $eDuty): array {

		$eStructure = $eConfiguration['amap'];
		$eDistribution = $eDuty['distribution'];

		$date = self::getDate($eDistribution);

		$before = s("Bonjour,")."\n\n".s("Une personne ne peut plus tenir sa permanence à la distribution du {date}, et le délai d'inscription est passé.", ['date' => $date]);
		$after = s("Pour tenir ce poste, répondez à cet e-mail et nous vous inscrirons.");

		$reason = s("Vous recevez ce message parce que vous adhérez à l'AMAP.");

		$facts = self::getFacts($eDistribution, $eDuty);
		$buttonLabel = s("Voir les permanences");
		$buttonUrl = \Lime::getUrl().VolunteerUi::url($eStructure);

		$text = \main\MailStructureUi::toText($before)."\n\n";
		$text .= \main\MailStructureUi::getItemsText($facts)."\n";
		$text .= \main\MailStructureUi::toText($after)."\n\n";
		$text .= $buttonLabel."\n".$buttonUrl."\n\n";
		$text .= \main\MailStructureUi::toText($reason);

		$rows = self::getTitle(s("Un poste de permanence se libère"));
		$rows .= \main\MailStructureUi::getText(nl2br($before));
		$rows .= \main\MailStructureUi::getItems($facts);
		$rows .= \main\MailStructureUi::getText(nl2br($after));
		$rows .= \main\MailStructureUi::getAction($buttonLabel, $buttonUrl);

		return \main\MailStructureUi::formatRows($eStructure, s("Un poste de permanence se libère pour le {date}", ['date' => $date]), $text, $rows, after: $reason);

	}

	/**
	 * L'accusé de souscription, au nom du producteur, à l'adhérent dont la souscription vient d'être
	 * signée, par lui ou pour lui. Le gabarit est celui de la structure, puisque c'est son client.
	 *
	 * Le document d'engagement est lié et jamais joint (règle 6 du cadrage G3) : il se régénère à jour
	 * depuis la fiche, là où une pièce jointe se figerait au jour de la signature. Le bouton vers la
	 * fiche ne paraît que pour un adhérent qui a un compte, la fiche demandant une connexion ;
	 * l'adhérent sans compte est invité à répondre, et la réponse va au producteur.
	 *
	 * Aucun échéancier : le document le porte, et l'accusé n'en dit pas plus que lui.
	 */
	public static function getSubscriptionSignedMail(Subscription $eSubscription): array {

		$eContract = $eSubscription['contract'];
		$eStructureProducer = $eContract['producer']['producer'];
		$eStructureAmap = $eContract['producer']['amap'];

		$before = s("Bonjour,")."\n\n".s("Votre souscription au contrat « {contract} » du producteur {producer} a été signée le {date}.", [
			'contract' => encode($eContract['name']),
			'producer' => encode($eStructureProducer['name']),
			'date' => \util\DateUi::textual($eSubscription['signedAt'], \util\DateUi::DATE)
		]);

		$facts = self::getSubscriptionFacts($eSubscription);
		$reason = s("Vous recevez ce message parce que vous avez désormais une souscription signée à votre nom.");

		$title = s("Votre souscription est signée");

		$text = \main\MailStructureUi::toText($before)."\n\n";
		$text .= \main\MailStructureUi::getItemsText($facts)."\n";

		$rows = self::getTitle($title);
		$rows .= \main\MailStructureUi::getText(nl2br($before));
		$rows .= \main\MailStructureUi::getItems($facts);

		if($eSubscription['customer']['user']->notEmpty()) {

			$after = s("Vous pouvez télécharger le document d'engagement depuis votre souscription.");
			$buttonLabel = s("Voir ma souscription");
			$buttonUrl = \Lime::getUrl().SubscriptionUi::urlSubscription($eStructureAmap, $eSubscription);

			$text .= \main\MailStructureUi::toText($after)."\n\n";
			$text .= $buttonLabel."\n".$buttonUrl."\n\n";

			$rows .= \main\MailStructureUi::getText($after);
			$rows .= \main\MailStructureUi::getAction($buttonLabel, $buttonUrl);

		} else {

			$after = s("Pour recevoir le document d'engagement, répondez à cet e-mail.");

			$text .= \main\MailStructureUi::toText($after)."\n\n";

			$rows .= \main\MailStructureUi::getText($after);

		}

		$text .= \main\MailStructureUi::toText($reason);

		$subject = s("Votre souscription à « {value} » est signée", $eContract['name']);

		return \main\MailStructureUi::formatRows($eStructureProducer, $subject, $text, $rows, after: $reason);

	}

	/**
	 * L'invitation à re-souscrire, au premier envoi comme aux relances. Le brouillon reprend le
	 * contrat précédent, et l'adhérent le signe lui-même : rien n'est engagé tant qu'il ne l'a pas fait.
	 *
	 * `$url` mène au brouillon, ou à l'invitation à rejoindre le collectif pour un adhérent qui n'a pas
	 * encore de compte (`SubscriptionLib::notifyRenewal()`) : le bouton dit lequel des deux.
	 */
	public static function getRenewalMail(Subscription $eSubscription, string $url): array {

		$eContract = $eSubscription['contract'];
		$eStructureProducer = $eContract['producer']['producer'];
		$eStructureAmap = $eContract['producer']['amap'];

		$before = s("Bonjour,")."\n\n".s("Le contrat « {contract} » du producteur {producer} est reconduit, {period}. {producer} a repris votre souscription au contrat précédent, elle attend votre signature.", [
			'contract' => encode($eContract['name']),
			'producer' => encode($eStructureProducer['name']),
			'period' => ContractUi::getPeriod($eContract)
		]);

		$facts = self::getSubscriptionFacts($eSubscription);

		if($eSubscription['customer']['user']->notEmpty()) {
			$buttonLabel = s("Voir ma souscription");
			$after = s("Si vous ne reprenez pas ce contrat, répondez à cet e-mail.");
		} else {
			$buttonLabel = s("Rejoindre l'AMAP");
			$after = s("Une fois votre compte créé, votre souscription vous attend dans votre espace sur {amap}. Si vous ne reprenez pas ce contrat, répondez à cet e-mail.", ['amap' => encode($eStructureAmap['name'])]);
		}

		$reason = s("Vous recevez ce message parce que vous aviez souscrit au contrat précédent.");

		$title = s("Le contrat est reconduit");

		$text = \main\MailStructureUi::toText($before)."\n\n";
		$text .= \main\MailStructureUi::getItemsText($facts)."\n";
		$text .= \main\MailStructureUi::toText($after)."\n\n";
		$text .= $buttonLabel."\n".$url."\n\n";
		$text .= \main\MailStructureUi::toText($reason);

		$rows = self::getTitle($title);
		$rows .= \main\MailStructureUi::getText(nl2br($before));
		$rows .= \main\MailStructureUi::getItems($facts);
		$rows .= \main\MailStructureUi::getText($after);
		$rows .= \main\MailStructureUi::getAction($buttonLabel, $url);

		$subject = s("Votre souscription au contrat « {value} » attend votre signature", $eContract['name']);

		return \main\MailStructureUi::formatRows($eStructureAmap, $subject, $text, $rows, after: $reason);

	}

	/**
	 * La relance du producteur à un adhérent dont des chèques manquent (`SubscriptionPaymentLib::remindChecks()`) :
	 * une ligne par contrat, avec le nombre de chèques, leur somme et leur ordre. `$rows` porte les lignes de
	 * l'adhérent dans le groupe « Chèques à remettre », chacune avec sa souscription lue pour l'e-mail.
	 *
	 * @param list<array{eSubscription: Subscription, remaining: int, amount: float}> $rows
	 */
	public static function getCheckRemindMail(array $rows): array {

		$eSubscription = $rows[0]['eSubscription'];
		$eStructureProducer = $eSubscription['contract']['producer']['producer'];
		$eStructureAmap = $eSubscription['contract']['producer']['amap'];

		$before = s("Bonjour,")."\n\n".s("{producer} attend encore vos chèques pour les échéances suivantes. Vous pouvez les remettre à {producer} ou à votre référent à la prochaine distribution.", [
			'producer' => encode($eStructureProducer['name'])
		]);

		$facts = [];

		foreach($rows as $row) {

			$eContract = $row['eSubscription']['contract'];

			$value = s("{count}, {amount}", [
				'count' => p("{value} chèque", "{value} chèques", $row['remaining']),
				'amount' => \util\TextUi::money($row['amount'])
			]);

			if($eContract['paymentCheckOrder'] !== NULL) {
				$value .= ', '.s("à l'ordre de {value}", encode($eContract['paymentCheckOrder']));
			}

			$facts[] = [encode($eContract['name']), $value];

		}

		$buttonLabel = s("Voir mes règlements");
		$url = \Lime::getUrl().HomeUi::urlSpace($eStructureAmap, 'payment');

		$reason = s("Vous recevez ce message parce que vous avez souscrit à ces contrats.");

		$title = s("Vos chèques à remettre");

		$text = \main\MailStructureUi::toText($before)."\n\n";
		$text .= \main\MailStructureUi::getItemsText($facts)."\n";
		$text .= $buttonLabel."\n".$url."\n\n";
		$text .= \main\MailStructureUi::toText($reason);

		$rows = self::getTitle($title);
		$rows .= \main\MailStructureUi::getText(nl2br($before));
		$rows .= \main\MailStructureUi::getItems($facts);
		$rows .= \main\MailStructureUi::getAction($buttonLabel, $url);

		$subject = s("Vos chèques à remettre à {value}", $eStructureProducer['name']);

		return \main\MailStructureUi::formatRows($eStructureAmap, $subject, $text, $rows, after: $reason);

	}

	/**
	 * La copie d'un contrat est ouverte : l'adhérent qui avait signé l'original retrouve sa souscription
	 * reprise dans l'onglet Contrats de son espace, et la signe ou la décline de là (`ContractLib::notifyContinuation()`).
	 * Rien n'est écrit pour lui avant ce geste, l'e-mail ne promet donc aucune place. Il ne promet pas
	 * non plus de pouvoir décliner : seule une ligne prête à reprendre le propose, et l'e-mail part
	 * aussi à ceux dont la ligne est écartée (`SubscriptionUi`, `CONTINUATION_READY`).
	 */
	public static function getContinuationMail(Contract $eContract): array {

		$eStructureProducer = $eContract['producer']['producer'];
		$eStructureAmap = $eContract['producer']['amap'];

		$url = \Lime::getUrl().SubscriptionUi::urlContracts($eStructureAmap);

		$before = s("Bonjour,")."\n\n".s("Le contrat « {contract} » du producteur {producer} est reconduit, {period}. Votre souscription au contrat précédent vous attend dans votre espace sur {amap}, remplie d'avance. Relisez-la avant de signer, vous ne pourrez pas toujours la reprendre telle quelle.", [
			'contract' => encode($eContract['name']),
			'producer' => encode($eStructureProducer['name']),
			'period' => ContractUi::getPeriod($eContract),
			'amap' => encode($eStructureAmap['name'])
		]);

		$buttonLabel = s("Voir mes contrats");
		$reason = s("Vous recevez ce message parce que vous aviez souscrit au contrat précédent.");

		$text = \main\MailStructureUi::toText($before)."\n\n";
		$text .= $buttonLabel."\n".$url."\n\n";
		$text .= \main\MailStructureUi::toText($reason);

		$rows = self::getTitle(s("Le contrat est reconduit"));
		$rows .= \main\MailStructureUi::getText(nl2br($before));
		$rows .= \main\MailStructureUi::getAction($buttonLabel, $url);

		$subject = s("Le contrat « {value} » est reconduit", $eContract['name']);

		return \main\MailStructureUi::formatRows($eStructureAmap, $subject, $text, $rows, after: $reason);

	}

	/**
	 * La copie d'une nouvelle souscription au producteur qui l'a demandée (R-73). Il est utilisateur
	 * du logiciel, donc le logiciel lui parle, et l'aparté dit où l'éteindre.
	 */
	public static function getSubscriptionSignedCopyMail(Subscription $eSubscription): array {

		$eContract = $eSubscription['contract'];
		$eProducer = $eContract['producer'];
		$eStructureProducer = $eProducer['producer'];
		$eStructureAmap = $eProducer['amap'];

		$customer = $eSubscription->getCustomerNamed(Contract::PRODUCER)->getName();

		$content = '<p>'.s("Bonjour,").'</p>';
		$content .= '<p>'.s("{customer} a souscrit au contrat « {contract} » dans {amap}, le {date}.", [
			'customer' => encode($customer),
			'contract' => encode($eContract['name']),
			'amap' => encode($eStructureAmap['name']),
			'date' => \util\DateUi::textual($eSubscription['signedAt'], \util\DateUi::DATE)
		]).'</p>';

		$facts = [s("Adhérent") => encode($customer)] + array_column(self::getSubscriptionFacts($eSubscription), 1, 0);

		return \main\MailSoftwareUi::format(
			s("Nouvelle souscription de {customer} au contrat « {contract} »", ['customer' => $customer, 'contract' => $eContract['name']]),
			$content,
			facts: $facts,
			buttonLabel: s("Voir la souscription"),
			buttonUrl: \Lime::getUrl().SubscriptionUi::url($eStructureProducer, $eSubscription),
			asideTitle: s("Vous ne voulez plus recevoir ces copies ?"),
			asideText: s("Coupez-les dans les <settings>paramètres de cette AMAP</settings>.", [
				'settings' => \main\MailSoftwareUi::linkTag(\Lime::getUrl().ProducerUi::urlDelivery($eStructureProducer, $eProducer))
			])
		);

	}

	/**
	 * La demande de changement de formule au producteur, qui doit y répondre : ce qu'elle change à ce
	 * qu'il livre et à la saison, au jour de la demande, et le bouton vers son accueil AMAP, où il
	 * accepte ou refuse.
	 */
	public static function getSubscriptionRequestCreatedMail(SubscriptionRequest $eSubscriptionRequest): array {

		$eSubscription = $eSubscriptionRequest['subscription'];
		$eContract = $eSubscription['contract'];
		$eProducer = $eContract['producer'];

		$customer = $eSubscription->getCustomerNamed(Contract::PRODUCER)->getName();

		$content = '<p>'.s("Bonjour,").'</p>';
		$content .= '<p>'.s("{customer} demande à changer de produit sur le contrat « {contract} » dans {amap}.", [
			'customer' => encode($customer),
			'contract' => encode($eContract['name']),
			'amap' => encode($eProducer['amap']['name'])
		]).'</p>';

		return \main\MailSoftwareUi::format(
			s("Demande de changement de produit de {customer}", ['customer' => $customer]),
			$content,
			facts: array_column(self::getSubscriptionRequestFacts($eSubscriptionRequest), 1, 0),
			buttonLabel: s("Répondre à la demande"),
			buttonUrl: \Lime::getUrl().ListUi::urlAmap($eProducer['producer'], $eProducer)
		);

	}

	/**
	 * L'annulation que le bureau demande au producteur en retirant de l'AMAP l'adhérent, ou le producteur
	 * lui-même (`SubscriptionRequest::retired`) : la date d'où elle part, et le bouton vers son accueil
	 * AMAP, où il répond comme à un changement de formule.
	 */
	public static function getSubscriptionRequestCancelMail(SubscriptionRequest $eSubscriptionRequest): array {

		$eSubscription = $eSubscriptionRequest['subscription'];
		$eContract = $eSubscription['contract'];
		$eProducer = $eContract['producer'];

		$customer = $eSubscription->getCustomerNamed(Contract::PRODUCER)->getName();

		$content = '<p>'.s("Bonjour,").'</p>';

		$values = [
			'customer' => encode($customer),
			'contract' => encode($eContract['name']),
			'amap' => encode($eProducer['amap']['name'])
		];

		$content .= '<p>'.($eSubscriptionRequest['retired'] === SubscriptionRequest::PRODUCER
			? s("{amap} vous demande d'annuler la souscription de l'adhérent {customer} au contrat « {contract} », car vous ne faites plus partie de l'AMAP.", $values)
			: s("{amap} vous demande d'annuler la souscription de l'adhérent {customer} au contrat « {contract} », car il ne fait plus partie de l'AMAP.", $values)
		).'</p>';

		$facts = [
			s("À partir du") => SubscriptionRequestUi::getDistributionDate($eSubscriptionRequest['distribution'])
		];

		return \main\MailSoftwareUi::format(
			s("Demande d'annulation de la souscription de {customer}", ['customer' => $customer]),
			$content,
			facts: $facts,
			buttonLabel: s("Répondre à la demande"),
			buttonUrl: \Lime::getUrl().ListUi::urlAmap($eProducer['producer'], $eProducer)
		);

	}

	/**
	 * L'arrêt que l'adhérent demande, au producteur qui doit y répondre : la date qu'il a choisie, puis
	 * ce que l'accord retirerait à la saison, comme sur la carte de son accueil AMAP.
	 */
	public static function getSubscriptionRequestStopMail(SubscriptionRequest $eSubscriptionRequest): array {

		$eSubscription = $eSubscriptionRequest['subscription'];
		$eContract = $eSubscription['contract'];
		$eProducer = $eContract['producer'];

		$customer = $eSubscription->getCustomerNamed(Contract::PRODUCER)->getName();

		$content = '<p>'.s("Bonjour,").'</p>';
		$content .= '<p>'.s("{customer} demande à arrêter sa souscription au contrat « {contract} » dans {amap}.", [
			'customer' => encode($customer),
			'contract' => encode($eContract['name']),
			'amap' => encode($eProducer['amap']['name'])
		]).'</p>';

		$facts = [
			s("À partir du") => SubscriptionRequestUi::getDistributionDate($eSubscriptionRequest['distribution']),
			s("Nouveau montant du contrat") => \util\TextUi::money($eSubscriptionRequest['amountSeasonCanceled'])
		];

		return \main\MailSoftwareUi::format(
			s("Demande d'arrêt de la souscription de {customer}", ['customer' => $customer]),
			$content,
			facts: $facts,
			buttonLabel: s("Répondre à la demande"),
			buttonUrl: \Lime::getUrl().ListUi::urlAmap($eProducer['producer'], $eProducer)
		);

	}

	/**
	 * L'arrêt accepté, à l'adhérent qui l'a demandé, au nom du producteur : la date d'où ses paniers
	 * s'arrêtent, celle de l'accord, qui a pu glisser depuis la demande.
	 */
	public static function getSubscriptionRequestStopAcceptedMail(SubscriptionRequest $eSubscriptionRequest): array {

		$eSubscription = $eSubscriptionRequest['subscription'];
		$eStructureProducer = $eSubscription['contract']['producer']['producer'];

		$before = s("Bonjour,")."\n\n".s("{producer} a accepté d'arrêter votre souscription au contrat « {contract} ».", [
			'producer' => encode($eStructureProducer['name']),
			'contract' => encode($eSubscription['contract']['name'])
		]);

		$facts = [
			[s("Plus de distribution à partir du"), SubscriptionRequestUi::getDistributionDate($eSubscriptionRequest['distribution'])],
			...SubscriptionPaymentUi::getExceedingFacts($eSubscription['cSubscriptionPaymentExceeding'])
		];

		$title = s("Votre souscription s'arrête");
		$subject = s("Votre souscription à « {value} » s'arrête", $eSubscription['contract']['name']);

		return self::getSubscriptionRequestAnswerMail($eSubscriptionRequest, $title, $subject, $before, $facts, s("Vous recevez ce message parce que vous avez demandé à arrêter votre souscription."));

	}

	/**
	 * L'arrêt refusé, à l'adhérent, avec le mot du producteur, que le refus exige.
	 */
	public static function getSubscriptionRequestStopRefusedMail(SubscriptionRequest $eSubscriptionRequest): array {

		$eSubscription = $eSubscriptionRequest['subscription'];
		$eStructureProducer = $eSubscription['contract']['producer']['producer'];

		$before = s("Bonjour,")."\n\n".s("{producer} a refusé d'arrêter votre souscription au contrat « {contract} ». Elle continue sans changement.", [
			'producer' => encode($eStructureProducer['name']),
			'contract' => encode($eSubscription['contract']['name'])
		]);

		$facts = [[s("Le mot de {value}", encode($eStructureProducer['name'])), \util\TextUi::multiline($eSubscriptionRequest['refusedReason'])]];

		$title = s("Votre souscription continue");
		$subject = s("Votre demande d'arrêt pour « {value} » est refusée", $eSubscription['contract']['name']);

		return self::getSubscriptionRequestAnswerMail($eSubscriptionRequest, $title, $subject, $before, $facts, s("Vous recevez ce message parce que vous avez demandé à arrêter votre souscription."));

	}

	/**
	 * L'annulation acceptée, à l'adhérent, au nom du producteur : qui le bureau a retiré de l'AMAP, puis
	 * la date d'où ses paniers s'arrêtent.
	 */
	public static function getSubscriptionRequestCancelAcceptedMail(SubscriptionRequest $eSubscriptionRequest): array {

		$eSubscription = $eSubscriptionRequest['subscription'];
		$eStructureProducer = $eSubscription['contract']['producer']['producer'];

		$values = [
			'producer' => encode($eStructureProducer['name']),
			'contract' => encode($eSubscription['contract']['name']),
			'amap' => encode($eSubscription['contract']['producer']['amap']['name'])
		];

		$before = s("Bonjour,")."\n\n".($eSubscriptionRequest['retired'] === SubscriptionRequest::PRODUCER
			? s("{producer} ne fait plus partie de l'AMAP et a accepté d'annuler votre souscription au contrat « {contract} », comme {amap} l'a demandé.", $values)
			: s("{producer} a accepté d'annuler votre souscription au contrat « {contract} », comme {amap} l'a demandé en vous sortant de l'AMAP.", $values)
		);

		$facts = [
			[s("Plus de distribution à partir du"), SubscriptionRequestUi::getDistributionDate($eSubscriptionRequest['distribution'])],
			...SubscriptionPaymentUi::getExceedingFacts($eSubscription['cSubscriptionPaymentExceeding'])
		];

		$title = s("Votre souscription est annulée");
		$subject = s("Votre souscription à « {value} » est annulée", $eSubscription['contract']['name']);
		$reason = s("Vous recevez ce message parce que vous aviez souscrit à ce contrat.");

		$text = \main\MailStructureUi::toText($before)."\n\n";
		$text .= \main\MailStructureUi::getItemsText($facts)."\n";
		$text .= \main\MailStructureUi::toText($reason);

		$rows = self::getTitle($title);
		$rows .= \main\MailStructureUi::getText(nl2br($before));
		$rows .= \main\MailStructureUi::getItems($facts);

		return \main\MailStructureUi::formatRows($eStructureProducer, $subject, $text, $rows, after: $reason);

	}

	/**
	 * L'annulation refusée, à l'adhérent seul, au nom du producteur, avec son mot, que le refus exige.
	 * L'e-mail de son retrait lui a dit que le producteur répondrait (`getCustomerRetiredMail()`) :
	 * celui-ci lui apprend qu'il reste engagé. Quand c'est le producteur que le bureau a retiré, rien ne
	 * l'a prévenu avant : le message commence par là. Le bureau lit le refus sur la fiche de la souscription.
	 */
	public static function getSubscriptionRequestCancelRefusedMail(SubscriptionRequest $eSubscriptionRequest): array {

		$eSubscription = $eSubscriptionRequest['subscription'];
		$eStructureProducer = $eSubscription['contract']['producer']['producer'];

		$values = [
			'producer' => encode($eStructureProducer['name']),
			'contract' => encode($eSubscription['contract']['name']),
			'amap' => encode($eSubscription['contract']['producer']['amap']['name'])
		];

		if($eSubscriptionRequest['retired'] === SubscriptionRequest::PRODUCER) {
			$before = s("Bonjour,")."\n\n".s("{producer} ne fait plus partie de l'AMAP. {amap} lui a demandé d'annuler votre souscription au contrat « {contract} », et le producteur a refusé. Votre souscription continue sans changement : vous recevez vos paniers et vous les payez comme le contrat le prévoit.", $values);
			$subject = s("Votre souscription à « {value} » continue malgré la sortie du producteur", $eSubscription['contract']['name']);
		} else {
			$before = s("Bonjour,")."\n\n".s("En vous sortant de l'AMAP, {amap} a demandé à {producer} d'annuler votre souscription au contrat « {contract} ». Le producteur a refusé. Votre souscription continue sans changement : vous recevez vos paniers et vous les payez comme le contrat le prévoit.", $values);
			$subject = s("Votre souscription à « {value} » continue malgré votre sortie de l'AMAP", $eSubscription['contract']['name']);
		}

		// La réponse à l'e-mail va au producteur quand il a une adresse (`SubscriptionRequestLib::notifyAnswered()`).
		if($eStructureProducer['legalEmail'] !== NULL) {
			$before .= "\n\n".s("Pour en parler avec le producteur, répondez à cet e-mail.");
		}

		$facts = [];

		if($eSubscriptionRequest['eDistributionLast']->notEmpty()) {
			$facts[] = [s("Dernière distribution"), SubscriptionRequestUi::getDistributionDate($eSubscriptionRequest['eDistributionLast'])];
		}

		$facts[] = [s("Le mot de {value}", encode($eStructureProducer['name'])), \util\TextUi::multiline($eSubscriptionRequest['refusedReason'])];

		$title = s("Votre souscription continue");

		return self::getSubscriptionRequestAnswerMail($eSubscriptionRequest, $title, $subject, $before, $facts, s("Vous recevez ce message parce que vous avez souscrit à ce contrat."));

	}

	/**
	 * Un geste du bureau sur une souscription, au producteur qui la livre, au nom de l'AMAP : il est
	 * toujours prévenu, le bureau ayant agi sur ce qu'il livre et facture
	 * (`SubscriptionLib::notifyByAmap()`).
	 */
	public static function getSubscriptionByAmapProducerMail(Subscription $eSubscription, string $gesture): array {

		$eStructureAmap = $eSubscription['contract']['producer']['amap'];

		$values = [
			'amap' => encode($eStructureAmap['name']),
			'customer' => encode($eSubscription->getCustomerNamed(Contract::PRODUCER)->getName()),
			'contract' => encode($eSubscription['contract']['name'])
		];

		$before = s("Bonjour,")."\n\n".match($gesture) {
			SubscriptionLib::BY_AMAP_CANCEL => s("{amap} a résilié la souscription de l'adhérent {customer} au contrat « {contract} ». Vous ne livrez plus cet adhérent après sa dernière distribution.", $values),
			SubscriptionLib::BY_AMAP_PRODUCT => s("{amap} a changé le produit de {customer} au contrat « {contract} ».", $values),
			SubscriptionLib::BY_AMAP_PAYMENT => s("{amap} a changé le règlement de {customer} au contrat « {contract} ».", $values)
		};

		$subjectValues = ['amap' => $eStructureAmap['name'], 'customer' => $eSubscription->getCustomerNamed(Contract::PRODUCER)->getName()];

		[$title, $subject] = match($gesture) {
			SubscriptionLib::BY_AMAP_CANCEL => [s("Souscription résiliée par l'AMAP"), s("{amap} résilie la souscription de {customer}", $subjectValues)],
			SubscriptionLib::BY_AMAP_PRODUCT => [s("Produit changé par l'AMAP"), s("{amap} change le produit de {customer}", $subjectValues)],
			SubscriptionLib::BY_AMAP_PAYMENT => [s("Règlement changé par l'AMAP"), s("{amap} change le règlement de {customer}", $subjectValues)]
		};

		$reason = s("Vous recevez ce message parce que vous livrez ce contrat.");

		return self::getSubscriptionByAmapMail($eStructureAmap, $title, $subject, $before, self::getSubscriptionByAmapFacts($eSubscription, $gesture), $reason);

	}

	/**
	 * Le même geste, à l'adhérent, quand le bureau a choisi de le prévenir.
	 */
	public static function getSubscriptionByAmapCustomerMail(Subscription $eSubscription, string $gesture): array {

		$eStructureAmap = $eSubscription['contract']['producer']['amap'];

		$values = [
			'amap' => encode($eStructureAmap['name']),
			'contract' => encode($eSubscription['contract']['name']),
			'producer' => encode($eSubscription['contract']['producer']['producer']['name'])
		];

		$before = s("Bonjour,")."\n\n".match($gesture) {
			SubscriptionLib::BY_AMAP_CANCEL => s("Le bureau de l'AMAP a résilié votre souscription au contrat « {contract} » du producteur {producer}. Vous ne recevez plus de panier après votre dernière distribution.", $values),
			SubscriptionLib::BY_AMAP_PRODUCT => s("Le bureau de {amap} a changé le produit de votre souscription au contrat « {contract} » de {producer}.", $values),
			SubscriptionLib::BY_AMAP_PAYMENT => s("Le bureau de {amap} a changé le règlement de votre souscription au contrat « {contract} » de {producer}.", $values)
		};

		$subjectValues = ['amap' => $eStructureAmap['name'], 'contract' => $eSubscription['contract']['name']];

		[$title, $subject] = match($gesture) {
			SubscriptionLib::BY_AMAP_CANCEL => [s("Souscription résiliée"), s("{amap} résilie votre souscription au contrat « {contract} »", $subjectValues)],
			SubscriptionLib::BY_AMAP_PRODUCT => [s("Produit changé"), s("{amap} change le produit de votre souscription au contrat « {contract} »", $subjectValues)],
			SubscriptionLib::BY_AMAP_PAYMENT => [s("Règlement changé"), s("{amap} change le règlement de votre souscription au contrat « {contract} »", $subjectValues)]
		};

		$reason = s("Vous recevez ce message parce que vous avez souscrit à ce contrat.");

		return self::getSubscriptionByAmapMail($eStructureAmap, $title, $subject, $before, self::getSubscriptionByAmapFacts($eSubscription, $gesture), $reason);

	}

	/**
	 * Ce que le geste a changé : la dernière distribution prise et le motif d'une résiliation, l'avant
	 * et l'après d'une formule ou d'un règlement, puis les chèques reçus qu'il laisse à remplacer ou à rendre.
	 */
	protected static function getSubscriptionByAmapFacts(Subscription $eSubscription, string $gesture): array {

		$eSubscriptionBefore = $eSubscription['eSubscriptionBefore'];

		$facts = match($gesture) {
			// Une souscription résiliée avant sa première distribution finit la veille de son début
			// (`Subscription::getEndAtEmpty()`) : cette date n'est pas une distribution prise.
			SubscriptionLib::BY_AMAP_CANCEL => array_merge(
				[[s("Dernière distribution"), $eSubscription['endAt'] < $eSubscription['startAt'] ? s("Aucune") : \util\DateUi::numeric($eSubscription['endAt'], \util\DateUi::DATE)]],
				$eSubscription['canceledReason'] === NULL ? [] : [[s("Motif"), encode($eSubscription['canceledReason'])]]
			),
			SubscriptionLib::BY_AMAP_PRODUCT => [
				[s("Avant"), SubscriptionUi::getFormula($eSubscriptionBefore)],
				[s("Désormais"), SubscriptionUi::getFormula($eSubscription)]
			],
			SubscriptionLib::BY_AMAP_PAYMENT => [
				[s("Avant"), mb_ucfirst(SubscriptionUi::getPaymentModeLabel(...$eSubscriptionBefore['payment']))],
				[s("Désormais"), mb_ucfirst(SubscriptionUi::getPaymentModeLabel(...$eSubscription['payment']))]
			]
		};

		return [...$facts, ...SubscriptionPaymentUi::getExceedingFacts($eSubscription['cSubscriptionPaymentExceeding'])];

	}

	protected static function getSubscriptionByAmapMail(\structure\Structure $eStructureAmap, string $title, string $subject, string $before, array $facts, string $reason): array {

		$text = \main\MailStructureUi::toText($before)."\n\n";
		$text .= \main\MailStructureUi::getItemsText($facts)."\n";
		$text .= \main\MailStructureUi::toText($reason);

		$rows = self::getTitle($title);
		$rows .= \main\MailStructureUi::getText(nl2br($before));
		$rows .= \main\MailStructureUi::getItems($facts);

		return \main\MailStructureUi::formatRows($eStructureAmap, $subject, $text, $rows, after: $reason);

	}

	/**
	 * L'adhérent que le bureau retire de l'AMAP, quand le bureau le prévient, au nom de l'AMAP : son
	 * adhésion, ce que devient chacune de ses souscriptions et chaque permanence libérée, sur ce que
	 * `CustomerLib::prepareRetire()` a posé et que le retrait a construit.
	 */
	public static function getCustomerRetiredMail(\structure\Structure $eStructureAmap, \selling\Customer $eCustomer): array {

		$before = s("Bonjour,")."\n\n".s("Le bureau de {amap} vous a sorti de l'AMAP le {date}.", [
			'amap' => encode($eStructureAmap['name']),
			'date' => \util\DateUi::numeric(\Clock::date())
		]);

		if($eCustomer['eMembershipCurrent']->notEmpty()) {
			$before .= ' '.s("Votre adhésion se termine ce jour.");
		}

		$facts = [];

		foreach($eCustomer['cSubscriptionRunning'] as $eSubscription) {

			$eSubscriptionRequest = $eSubscription['eSubscriptionRequestCancel'];

			$facts[] = [encode($eSubscription['contract']['name']), match($eSubscription['leave']) {
				CustomerLib::LEAVE_KEEP => $eSubscriptionRequest['eDistributionLast']->empty()
					? s("votre souscription continue")
					: s("votre souscription continue jusqu'au {value}", \util\DateUi::numeric($eSubscriptionRequest['eDistributionLast']['shopDate']['deliveryDate'])),
				CustomerLib::LEAVE_CANCEL => s("le bureau demande à {producer} de l'annuler à partir du {date}, et vous recevrez sa réponse", [
					'date' => SubscriptionRequestUi::getDistributionDate($eSubscriptionRequest['distribution']),
					'producer' => encode($eSubscription['contract']['producer']['producer']['name'])
				])
			}];

		}

		foreach($eCustomer['cVolunteerUpcoming'] as $eVolunteer) {
			$facts[] = [s("Permanence du {value}", \util\DateUi::numeric($eVolunteer['deliveryDate'])), s("libérée")];
		}

		return self::getCustomerMail($eStructureAmap, s("Vous ne faites plus partie de {value}", $eStructureAmap['name']), $before, $facts, s("Vous recevez ce message parce que vous adhériez à l'AMAP."));

	}

	/**
	 * L'adhérent que le bureau réintègre dans l'AMAP, quand le bureau le prévient, au nom de l'AMAP : ses souscriptions
	 * qui continuent et celles qui restent arrêtées, sur ce que `CustomerLib::restore()` a posé.
	 */
	public static function getCustomerRestoredMail(\structure\Structure $eStructureAmap, \selling\Customer $eCustomer): array {

		$before = s("Bonjour,")."\n\n".s("Depuis le {value}, vous faites de nouveau partie de l'AMAP.", \util\DateUi::numeric(\Clock::date()));

		$facts = [];

		foreach($eCustomer['cSubscriptionContinued'] as $eSubscription) {
			$facts[] = [encode($eSubscription['contract']['name']), s("votre souscription continue")];
		}

		foreach($eCustomer['cSubscriptionCanceled'] as $eSubscription) {
			$facts[] = [encode($eSubscription['contract']['name']), $eSubscription['stillServed']
				? s("votre souscription continue jusqu'au {value}", \util\DateUi::numeric($eSubscription['endAt']))
				: s("votre souscription reste arrêtée")
			];
		}

		return self::getCustomerMail($eStructureAmap, s("Vous faites de nouveau partie de {value}", $eStructureAmap['name']), $before, $facts, s("Vous recevez ce message parce que vous adhérez à l'AMAP."));

	}

	private static function getCustomerMail(\structure\Structure $eStructureAmap, string $title, string $before, array $facts, string $reason): array {

		$text = \main\MailStructureUi::toText($before)."\n\n";

		if($facts !== []) {
			$text .= \main\MailStructureUi::getItemsText($facts)."\n";
		}

		$text .= \main\MailStructureUi::toText($reason);

		$rows = self::getTitle(encode($title));
		$rows .= \main\MailStructureUi::getText(nl2br($before));

		if($facts !== []) {
			$rows .= \main\MailStructureUi::getItems($facts);
		}

		return \main\MailStructureUi::formatRows($eStructureAmap, $title, $text, $rows, after: $reason);

	}

	/**
	 * L'adhérent que le bureau désigne référent, au nom de l'AMAP : un seul e-mail pour les producteurs
	 * d'un même envoi (`ReferentLib::notifyCreated()`). Les formes sont sans genre, objet compris
	 * (arbitrage du 23/11) : `user.sex` est facultatif, le texte ne peut pas s'accorder sur lui.
	 *
	 * @param array $producers Les noms des producteurs, bruts, dans l'ordre de leur désignation.
	 */
	public static function getReferentCreatedMail(\structure\Structure $eStructureAmap, array $producers): array {

		$count = count($producers);

		$names = AlertUi::getList(array_map(encode(...), $producers));

		$title = p("{amap} vous confie le rôle de référent du producteur {producer}", "{amap} vous confie le rôle de référent de {value} producteurs", $count, ['amap' => encode($eStructureAmap['name']), 'producer' => encode($producers[0])]);

		// L'objet n'est pas du HTML : les noms y passent tels quels, comme dans `getProducerLeftMail()`.
		$subject = p("{amap} vous confie le rôle de référent du producteur {producer}", "{amap} vous confie le rôle de référent de {value} producteurs", $count, ['amap' => $eStructureAmap['name'], 'producer' => $producers[0]]);

		// Le titre nomme un producteur seul, et ne donne que le nombre à partir de deux : la phrase ne nomme
		// les producteurs que dans le second cas, pour ne pas redire le titre.
		$before = s("Bonjour,")."\n\n".p("Vous pouvez désormais ouvrir ses contrats et y inscrire les adhérents.", "Pour {producers}, vous pouvez désormais ouvrir les contrats et y inscrire les adhérents.", $count, ['producers' => $names]);

		$url = \Lime::getUrl().\structure\StructureUi::urlAmapProducers($eStructureAmap);

		$buttonLabel = s("Voir mes producteurs");
		$reason = s("Vous recevez ce message parce que vous adhérez à l'AMAP.");

		// La version texte, que `formatRows()` écrit sans titre, le prend en tête pour rester lisible seule.
		$text = \main\MailStructureUi::toText($title)."\n\n";
		$text .= \main\MailStructureUi::toText($before)."\n\n";
		$text .= $buttonLabel."\n".$url."\n\n";
		$text .= \main\MailStructureUi::toText($reason);

		$rows = self::getTitle($title);
		$rows .= \main\MailStructureUi::getText(nl2br($before));
		$rows .= \main\MailStructureUi::getAction($buttonLabel, $url);

		return \main\MailStructureUi::formatRows($eStructureAmap, $subject, $text, $rows, after: $reason);

	}

	/**
	 * L'accord à l'adhérent. La nouvelle formule ne court qu'une fois signée (arbitrage du 11/10,
	 * H3), et la phrase le dit : jusque-là, rien ne change à ce qu'il reçoit.
	 */
	public static function getSubscriptionRequestAcceptedMail(SubscriptionRequest $eSubscriptionRequest): array {

		$eSubscription = $eSubscriptionRequest['subscription'];
		$eStructureProducer = $eSubscription['contract']['producer']['producer'];

		$before = s("Bonjour,")."\n\n".s("{producer} a accepté votre demande de changement de produit sur le contrat « {contract} ». Vous gardez votre produit actuel jusqu'à ce que vous signiez le nouveau.", [
			'producer' => encode($eStructureProducer['name']),
			'contract' => encode($eSubscription['contract']['name'])
		]);

		$title = s("Votre changement de produit est accepté");
		$subject = s("Votre changement de produit pour « {value} » est accepté", $eSubscription['contract']['name']);

		return self::getSubscriptionRequestAnswerMail($eSubscriptionRequest, $title, $subject, $before, self::getSubscriptionRequestFacts($eSubscriptionRequest), s("Vous recevez ce message parce que vous avez demandé à changer de produit."));

	}

	/**
	 * Le refus à l'adhérent, avec le mot du producteur, que le refus exige.
	 */
	public static function getSubscriptionRequestRefusedMail(SubscriptionRequest $eSubscriptionRequest): array {

		$eSubscription = $eSubscriptionRequest['subscription'];
		$eStructureProducer = $eSubscription['contract']['producer']['producer'];

		$before = s("Bonjour,")."\n\n".s("{producer} a refusé votre demande de changement pour le produit {product} sur le contrat « {contract} ». Votre souscription ne change pas.", [
			'producer' => encode($eStructureProducer['name']),
			'product' => encode($eSubscriptionRequest['product']['name']),
			'contract' => encode($eSubscription['contract']['name'])
		]);

		$facts = [[s("Le mot de {value}", encode($eStructureProducer['name'])), \util\TextUi::multiline($eSubscriptionRequest['refusedReason'])]];

		$title = s("Votre changement de produit est refusé");
		$subject = s("Votre changement de produit pour « {value} » est refusé", $eSubscription['contract']['name']);

		return self::getSubscriptionRequestAnswerMail($eSubscriptionRequest, $title, $subject, $before, $facts, s("Vous recevez ce message parce que vous avez demandé à changer de produit."));

	}

	/**
	 * Le gabarit commun aux réponses à l'adhérent : la structure productrice lui parle, et la réponse
	 * à l'e-mail va au producteur (`SubscriptionRequestLib::notifyAnswered()`). `$reason` est la phrase
	 * de pied, qui dit ce qu'il avait demandé.
	 */
	protected static function getSubscriptionRequestAnswerMail(SubscriptionRequest $eSubscriptionRequest, string $title, string $subject, string $before, array $facts, string $reason): array {

		$eStructureProducer = $eSubscriptionRequest['subscription']['contract']['producer']['producer'];

		$text = \main\MailStructureUi::toText($before)."\n\n";
		$text .= \main\MailStructureUi::getItemsText($facts)."\n";
		$text .= \main\MailStructureUi::toText($reason);

		$rows = self::getTitle($title);
		$rows .= \main\MailStructureUi::getText(nl2br($before));
		$rows .= \main\MailStructureUi::getItems($facts);

		return \main\MailStructureUi::formatRows($eStructureProducer, $subject, $text, $rows, after: $reason);

	}

	/**
	 * Ce que la demande change, en paires comme `getSubscriptionFacts()` : la formule, la date d'où la
	 * nouvelle part, et la saison. Les chiffres sont ceux de `SubscriptionRequestLib::prepareChange()`,
	 * les mêmes que la carte du producteur ; une formule que le contrat ne propose plus n'a plus de
	 * saison à dire.
	 */
	protected static function getSubscriptionRequestFacts(SubscriptionRequest $eSubscriptionRequest): array {

		$eDistribution = ($eSubscriptionRequest['status'] === SubscriptionRequest::ACCEPTED or $eSubscriptionRequest['eDistributionFirst']->empty())
			? $eSubscriptionRequest['distribution']
			: $eSubscriptionRequest['eDistributionFirst'];

		$facts = [
			[s("Produit actuel"), encode($eSubscriptionRequest['subscription']['product']['name'])],
			[s("Nouveau produit"), encode($eSubscriptionRequest['product']['name'])],
			[s("À partir du"), SubscriptionRequestUi::getDistributionDate($eDistribution)]
		];

		$productId = $eSubscriptionRequest['product']['id'];

		if($eSubscriptionRequest['cContractProductOffered']->offsetExists($productId)) {
			$facts[] = [s("Nouveau montant du contrat"), \util\TextUi::money($eSubscriptionRequest['changes'][$productId]['amountSeason'])];
		}

		return $facts;

	}

	/**
	 * Les chiffres de la souscription tels que sa fiche les montre, en paires pour
	 * `StructureUi::getItems()` comme ceux des permanences (`getFacts()`). Le compte est celui des
	 * paniers payés, comme la ligne « Montant » du document d'engagement : en report, le panier d'une
	 * absence sort des distributions retenues et reste payé.
	 *
	 * Une commande par date n'a ni formule ni prix de la distribution : chaque date commandée a sa
	 * ligne, la date en libellé et ses produits en valeur, puisque c'est ce que l'adhérent a signé
	 * (`SubscriptionLib::getForMail()` pose les dates).
	 *
	 * Une souscription née d'un changement de produit reprend les chèques remis pour l'ancienne : ceux qui dépassent
	 * ses échéances se disent ici, à la signature qui vient de les y poser.
	 */
	protected static function getSubscriptionFacts(Subscription $eSubscription): array {

		if($eSubscription['contract']['profile'] === Contract::ORDER_BY_DATE) {

			$facts = [];

			foreach($eSubscription['cSubscriptionDistribution'] as $eSubscriptionDistribution) {
				$facts[] = [DistributionUi::getDistributionTitle($eSubscriptionDistribution['distribution']), SubscriptionUi::getOrderedProducts($eSubscriptionDistribution['cSubscriptionDistributionProduct'])];
			}

			$facts[] = [s("Point de retrait"), encode($eSubscription['shopPoint']['name'])];
			$facts[] = [s("Distributions commandées"), (string)$eSubscription['billedDistributions']];
			$facts[] = [s("Montant du contrat"), \util\TextUi::money($eSubscription['amountShown'])];

			return [...$facts, ...SubscriptionPaymentUi::getExceedingFacts($eSubscription['cSubscriptionPaymentExceeding'])];

		}

		return [
			[s("Produit"), SubscriptionUi::getFormula($eSubscription)],
			[s("Point de retrait"), encode($eSubscription['shopPoint']['name'])],
			[s("Distributions"), (string)$eSubscription['billedDistributions']],
			[s("Prix de la distribution"), \util\TextUi::money($eSubscription['amountDistributionShown'])],
			[s("Montant du contrat"), \util\TextUi::money($eSubscription['amountShown'])],
			...SubscriptionPaymentUi::getExceedingFacts($eSubscription['cSubscriptionPaymentExceeding'])
		];

	}

	/**
	 * Le titre en tête de corps, que la maquette pose sur les deux courriels du collectif et que
	 * `\main\MailStructureUi` n'a pas de brique pour rendre.
	 *
	 * Un titre qui sert aussi de sujet se construit avec les noms tels quels, le sujet d'un e-mail n'étant
	 * pas du HTML, et s'encode entier ici.
	 *
	 * Le `font-family` est reposé sur le `<b>` alors que la rangée le porte déjà : Outlook Windows
	 * rend par Word, qui ne l'hérite pas sur un élément qui change de taille.
	 */
	protected static function getTitle(string $title): string {

		return \main\MailStructureUi::getText('<b style="font-family: '.\main\MailStructureUi::FONT.'; font-size: 20px; line-height: 28px;">'.$title.'</b>');

	}

	/**
	 * « jeudi 24 septembre », la date telle que les trois corps la nomment au fil de la phrase, avec
	 * l'année quand elle n'est pas celle en cours.
	 */
	protected static function getDate(Distribution $eDistribution): string {

		return lcfirst(DistributionUi::getDistributionTitle($eDistribution));

	}

	/**
	 * Le bloc de faits, que les deux gabarits rendent en deux colonnes **en HTML** : c'est la
	 * construction graphique qui porte le lien entre un libellé et sa valeur, à la place d'une
	 * tournure « x : y ». Le rendu texte des deux, lui, écrit « Distribution : jeudi 24 septembre »,
	 * et c'est la forme du cadriciel, partagée par tout le produit.
	 *
	 * Les paires sont la forme de `StructureUi::getItems()`, deux postes pouvant porter le même
	 * libellé ; `SoftwareAiUi::format()` attend les siennes indexées par libellé, d'où l'
	 * `array_column()` de l'alerte.
	 *
	 * La ligne « Créneau » disparaît quand ni la distribution ni son point de retrait n'en posent un,
	 * plutôt que de s'afficher vide.
	 *
	 * Un poste d'une date de plusieurs points dit où il se tient (`ePoint`, `DutyLib::fillPoint()`), et
	 * le créneau est alors celui de ce point : l'amplitude de la date donnerait à l'inscrit l'heure où
	 * ouvre un autre point.
	 */
	protected static function getFacts(Distribution $eDistribution, Duty $eDuty = new Duty()): array {

		$facts = [[s("Distribution"), self::getDate($eDistribution)]];

		if($eDuty->notEmpty() and $eDuty['ePoint']->notEmpty()) {
			$facts[] = [s("Point de retrait"), DistributionUi::getPointLine($eDuty['ePoint'])];
			$slot = DistributionUi::getPointSlotValue($eDistribution, $eDuty['ePoint']);
		} else {
			$slot = DistributionUi::getSlotValue($eDistribution);
		}

		if($slot !== NULL) {
			$facts[] = [s("Créneau"), $slot];
		}

		if($eDuty->notEmpty()) {
			$facts[] = [s("Poste"), encode($eDuty['name'])];
		}

		return $facts;

	}

	/**
	 * L'e-mail de la distribution, à un adhérent qui y retire un panier ou une commande, ou qui peut
	 * encore y commander (`RemindLib::remindDistribution()`). Un seul e-mail par adhérent et par
	 * distribution, tous producteurs confondus : il dit ce que la carte de la date de son espace montre,
	 * et son bouton y mène.
	 *
	 * Le pied porte un seul lien, qui arrête l'e-mail pour la fiche dans cette AMAP (`RemindStop`) :
	 * l'e-mail n'appartient à aucune souscription.
	 */
	public static function getDistributionRemindMail(Distribution $eDistributionHome, \mail\Customize $eCustomize): array {

		$eDistributionHome->expects(['eConfiguration', 'stopKey']);

		$eStructureAmap = $eDistributionHome['eConfiguration']['amap'];

		// L'adhérent sorti de l'AMAP ne commande plus
		$reason = self::isRetired($eDistributionHome['eCustomer'])
			? s("{value} vous envoie cet e-mail avant chaque distribution où un panier vous attend.", encode($eStructureAmap['name']))
			: s("{value} vous envoie cet e-mail avant chaque distribution où un panier vous attend, ou où vous pouvez encore commander.", encode($eStructureAmap['name']));

		$links = [[s("Ne plus recevoir cet e-mail"), \Lime::getUrl().RemindUi::urlUnsubscribe($eStructureAmap, $eDistributionHome['stopKey'])]];

		return self::getCustomizedRemindMail(Configuration::CUSTOMIZE_REMIND_DISTRIBUTION, $eDistributionHome, $eCustomize, ...self::getRemindFooter($reason, $links));

	}

	/**
	 * Le texte de l'e-mail de la distribution, sur la carte rangée par `RemindLib::groupHomeByProducer()` :
	 * le point de retrait et son créneau, puis un tableau par producteur, et le bouton vers la carte.
	 *
	 * Le bloc `content` porte les faits avec les tableaux : un adhérent qui retire à deux points le même
	 * jour lit chaque point en tête de sa partie, ce qu'un bloc de faits à part ne saurait pas placer.
	 */
	protected static function getDistributionParts(Distribution $eDistributionHome): array {

		$eDistributionHome->expects(['eConfiguration', 'eCustomer', 'cPointHome', 'cProducerOther']);

		$eStructureAmap = $eDistributionHome['eConfiguration']['amap'];

		$content = '';
		$contentText = [];

		foreach($eDistributionHome['cPointHome'] as $ePoint) {

			$facts = [[s("Point de retrait"), DistributionUi::getPointLine($ePoint)]];

			$slot = DistributionUi::getPointSlotValue($eDistributionHome, $ePoint);

			if($slot !== NULL) {
				$facts[] = [s("Créneau"), $slot];
			}

			$content .= \main\MailStructureUi::getItems($facts);
			$contentText[] = implode("\n", \main\MailStructureUi::getItemsLines($facts));

			foreach($ePoint['cProducerHome'] as $eProducer) {

				[$items, $lines] = self::getDistributionProducer($eStructureAmap, $eProducer);

				// Une commande par date dont plus aucun produit ne reste ce jour-là n'apporte aucune rangée.
				if($items === []) {
					continue;
				}

				$name = $eProducer['producer']['name'];

				$content .= \main\MailStructureUi::getItems($items, encode($name));
				$contentText[] = mb_strtoupper($name)."\n".implode("\n", $lines);

			}

		}

		if($eDistributionHome['cProducerOther']->notEmpty()) {

			$producers = SubscriptionPaymentUi::getList($eDistributionHome['cProducerOther']->makeArray(fn(Producer $eProducer) => encode($eProducer['producer']['name'])));

			$sentence = p("{value} livre aussi à cette distribution.", "{value} livrent aussi à cette distribution.", $eDistributionHome['cProducerOther']->count(), ['value' => $producers]);

			$content .= \main\MailStructureUi::getText(self::getDistributionNote($sentence));
			$contentText[] = \main\MailStructureUi::toText($sentence);

		}

		$buttonLabel = s("Voir ma distribution");
		$buttonUrl = \Lime::getUrl().HomeUi::urlDistribution($eStructureAmap, $eDistributionHome['shopDate']['deliveryDate'], self::isRetired($eDistributionHome['eCustomer']));

		return [
			[
				'customer' => self::getCustomerHello($eDistributionHome['eCustomer']),
				'structure' => encode($eStructureAmap['name']),
				'date' => self::getDate($eDistributionHome),
				'content' => encode(implode("\n\n", $contentText)),
				'link' => encode($buttonLabel."\n".$buttonUrl)
			],
			[
				'content' => $content,
				'link' => \main\MailStructureUi::getAction($buttonLabel, $buttonUrl)
			]
		];

	}

	/**
	 * Le tableau d'un producteur : une rangée par produit, sa quantité à droite, puis ses commandes
	 * encore ouvertes, puis ce qui lui est à régler ce jour. Un panier qui ne se retire pas dit son état
	 * en première ligne grise sous son nom, la colonne de droite ne portant que des quantités (décidé
	 * le 2026-11-12) : un e-mail ne sait pas dans quelle largeur il s'ouvre.
	 *
	 * @return array{0: list<array{0: string, 1: string}>, 1: list<string>} les rangées en HTML, puis en texte
	 */
	protected static function getDistributionProducer(\structure\Structure $eStructureAmap, Producer $eProducer): array {

		$items = [];
		$lines = [];
		$dues = [];

		foreach($eProducer['cSubscriptionDistribution'] as $eSubscriptionDistribution) {

			$eSubscription = $eSubscriptionDistribution['subscription'];
			$eContract = $eSubscription['contract'];

			$notes = [];

			if($eProducer['severalContracts']) {
				$notes[] = encode($eContract['name']);
			}

			if($eSubscription['eCustomerHolder']->notEmpty()) {
				$notes[] = s("Souscription de {value}", encode($eSubscription['eCustomerHolder']->getName()));
			}

			if($eSubscriptionDistribution['amountDue'] !== NULL) {
				$dues[] = \util\TextUi::money($eSubscriptionDistribution['amountDue']);
			}

			// Une commande par date retirée du contrat se nomme par son contrat, qui ne se répète pas dessous.
			if($eSubscriptionDistribution['withdrawn']) {

				$state = s("déduit, {value} de moins", \util\TextUi::money($eSubscriptionDistribution['amountWithdrawn']));

				[$items[], $lines[]] = match($eContract['profile']) {
					Contract::SEASON_BASKET => self::getDistributionRow(encode($eSubscription['product']['name']), $state, NULL, $notes, NULL),
					Contract::ORDER_BY_DATE => self::getDistributionRow(encode($eContract['name']), $state, NULL, array_slice($notes, $eProducer['severalContracts'] ? 1 : 0), NULL)
				};

				continue;

			}

			if($eContract['profile'] === Contract::ORDER_BY_DATE) {

				foreach($eSubscriptionDistribution['cSubscriptionDistributionProduct'] as $eSubscriptionDistributionProduct) {
					[$items[], $lines[]] = self::getDistributionRow(encode($eSubscriptionDistributionProduct['product']['name']), NULL, ContractProductUi::getQuantity($eSubscriptionDistributionProduct['product'], $eSubscriptionDistributionProduct['number'], times: TRUE), $notes, NULL);
				}

				continue;

			}

			foreach($eSubscriptionDistribution['cSubscriptionDistributionHosted'] as $eSubscriptionDistributionHosted) {
				$arguments = ['value' => ContractProductUi::getQuantity($eSubscription['product'], $eSubscriptionDistributionHosted['quantity']), 'date' => lcfirst(DistributionUi::getDistributionTitle($eSubscriptionDistributionHosted['distribution']))];
				$notes[] = $eSubscriptionDistributionHosted['advanced']
					? p("dont {value} avancé du {date}", "dont {value} avancés du {date}", $eSubscriptionDistributionHosted['quantity'], $arguments)
					: p("dont {value} reporté du {date}", "dont {value} reportés du {date}", $eSubscriptionDistributionHosted['quantity'], $arguments);
			}

			[$items[], $lines[]] = self::getDistributionRow(
				encode($eSubscription['product']['name']),
				$eSubscriptionDistribution['served'] ? NULL : HomeUi::getDistributionAbsence($eSubscriptionDistribution),
				ContractProductUi::getQuantity($eSubscription['product'], $eSubscriptionDistribution['quantity'], times: TRUE),
				$notes,
				DistributionContentUi::getMemberContent($eSubscriptionDistribution)
			);

		}

		foreach($eProducer['cSubscriptionOrder'] as $eSubscription) {

			$sentence = s("Vous n'avez rien commandé pour cette date. Vous pouvez commander jusqu'au {date} à {hour}.", [
				'date' => DistributionUi::getDayInSentence($eSubscription['orderUntil']),
				'hour' => substr($eSubscription['orderUntil'], 11, 5)
			]);

			$url = \Lime::getUrl().SubscriptionUi::urlSubscription($eStructureAmap, $eSubscription).'#'.SubscriptionUi::ANCHOR_ORDER;
			$contract = encode($eSubscription['contract']['name']);

			// Aucune rangée d'un e-mail ne se clique, le lien se lit donc en clair, et sous la phrase :
			// à droite, il ne lui laisserait que la largeur qu'un mot lui abandonne.
			$items[] = [$contract.'<br/>'.self::getDistributionSmall($sentence).'<br/><b>'.\main\MailStructureUi::linkTag($url).s("Commander").'</a></b>', ''];
			$lines[] = \main\MailStructureUi::toText($contract)."\n".$sentence."\n".s("Commander")."\n".$url;

		}

		foreach($dues as $due) {
			$items[] = [s("À régler ce jour"), $due];
			$lines[] = implode("\n", \main\MailStructureUi::getItemsLines([[s("À régler ce jour"), $due]]));
		}

		return [$items, $lines];

	}

	/**
	 * Une rangée de produit : son nom, puis en gris son état et ses notes, puis le contenu annoncé. En
	 * texte, le produit et sa quantité ou « produit, état » sur une ligne, le reste dessous.
	 *
	 * @param string $name le nom, déjà échappé
	 * @param ?string $quantity la quantité avec son unité ou derrière « × », déjà échappée
	 * @param list<string> $notes les lignes grises, déjà échappées
	 * @return array{0: array{0: string, 1: string}, 1: string} la rangée en HTML, puis en texte
	 */
	protected static function getDistributionRow(string $name, ?string $state, ?string $quantity, array $notes, ?string $content): array {

		$notesShown = ($state === NULL) ? $notes : [$state, ...$notes];

		$left = $name;

		if($notesShown !== []) {
			$left .= '<br/>'.self::getDistributionNote(implode('<br/>', $notesShown));
		}

		if($content !== NULL) {
			$left .= '<br/>'.self::getDistributionSmall(\util\TextUi::multiline($content));
		}

		$right = ($state === NULL) ? $quantity : '';

		$text = $name.(($state === NULL) ? ' '.$right : ', '.$state);

		foreach($notes as $note) {
			$text .= "\n".$note;
		}

		if($content !== NULL) {
			$text .= "\n".encode($content);
		}

		return [[$left, $right], \main\MailStructureUi::toText($text)];

	}

	/** La ligne grise d'une rangée, du gris des libellés du tableau (`MailBlockUi::getItemsTable()`). */
	protected static function getDistributionNote(string $html): string {
		return '<span style="font-size: 13px; line-height: 19px; color: #7b908c; font-weight: normal;">'.$html.'</span>';
	}

	protected static function getDistributionSmall(string $html): string {
		return '<span style="font-size: 13px; line-height: 19px;">'.$html.'</span>';
	}

	/**
	 * L'annulation d'une livraison par le producteur (G9-21, H9), au nom du collectif comme le contenu
	 * du panier : à chaque adhérent prévenu, et en copie au bureau quand `$eCustomer` est vide. Le mot
	 * du producteur, s'il en a laissé un, vient tel qu'il l'a écrit.
	 *
	 * La déduction ne se dit que s'il en reste une (`$deducted`) : les paniers reportés sur la date qui
	 * partent à la suivante de leur contrat (`$cSubscriptionDistributionMoved`, G11-05) se disent à
	 * l'adhérent un par un avec leur nouvelle date, et se comptent au bureau. `$orders` compte les
	 * commandes de la boutique annulées avec la livraison, celles du client ou toutes pour le bureau.
	 * `$cSubscriptionDistributionShared` porte les paniers dont ce lecteur est le second adhérent
	 * (`getSharedConsequences()`).
	 *
	 * Le client d'une commande qu'aucun panier ne fait prévenir reçoit aussi cet e-mail quand la
	 * livraison est reportée, sa commande étant annulée : `$by` dit alors qui reporte et signe le mot.
	 */
	public static function getDeliveryCanceledMail(\structure\Structure $eStructureAmap, \structure\Structure $eStructureProducer, DistributionHolder $eDistributionHolder, bool $deducted, \Collection $cSubscriptionDistributionMoved, \selling\Customer $eCustomer = new \selling\Customer(), int $orders = 0, string $by = 'producer', \Collection $cSubscriptionDistributionShared = new \Collection()): array {

		$eDistribution = $eDistributionHolder['distribution'];
		$producer = encode($eStructureProducer['name']);
		$forBureau = $eCustomer->empty();

		$date = self::getDate($eDistribution);

		$title = s("{producer} ne livre pas le {date}", ['producer' => $eStructureProducer['name'], 'date' => $date]);

		$consequences = [];

		if($deducted) {

			if($forBureau === FALSE) {
				$consequences[] = s("Votre panier de ce jour est déduit du montant de votre contrat.");
			} else if($cSubscriptionDistributionMoved->notEmpty()) {
				$consequences[] = s("Les autres livraisons de ce jour sont déduites du montant des contrats.");
			} else {
				$consequences[] = s("Les livraisons de ce jour sont déduites du montant des contrats.");
			}

		}

		if($forBureau) {

			if($cSubscriptionDistributionMoved->notEmpty()) {
				$consequences[] = p("La livraison reportée sur cette date passe à la distribution suivante de son contrat.", "Les {value} livraisons reportées sur cette date passent à la distribution suivante de leur contrat.", $cSubscriptionDistributionMoved->count());
			}

		} else {

			foreach($cSubscriptionDistributionMoved as $eSubscriptionDistribution) {
				$consequences[] = s("Votre panier du {from}, reporté sur cette date, passe au {date}.", [
					'from' => self::getDate($eSubscriptionDistribution['distribution']),
					'date' => self::getDate($eSubscriptionDistribution['eDistributionNext'])
				]);
			}

			$consequences = [...$consequences, ...self::getSharedConsequences($cSubscriptionDistributionShared)];

		}

		if($orders > 0) {
			$consequences[] = self::getOrdersCanceled($orders, $producer, $forBureau);
		}

		if($forBureau or $eCustomer['firstName'] === NULL) {
			$hello = s("Bonjour,");
		} else {
			$hello = s("Bonjour {value},", encode($eCustomer['firstName']));
		}

		$before = $hello."\n\n".s("{producer} ne livre pas à la distribution du {date}.", ['producer' => $producer, 'date' => $date])."\n".implode("\n", $consequences);

		$text = \main\MailStructureUi::toText($before)."\n\n";

		$rows = self::getTitle(encode($title));
		$rows .= \main\MailStructureUi::getText(nl2br($before));

		[$rows, $text] = self::addDeliveryMessage($rows, $text, $eDistributionHolder, ($by === 'producer') ? $producer : encode($eStructureAmap['name']));

		if($forBureau) {
			$reason = s("Vous recevez ce message parce que vous gérez {value}.", encode($eStructureAmap['name']));
		} else if($deducted === FALSE and $cSubscriptionDistributionMoved->empty() and $cSubscriptionDistributionShared->empty()) {
			$reason = self::getOrderReason($orders);
		} else {

			$buttonLabel = s("Voir ma distribution");
			$buttonUrl = self::getCanceledUrl($eStructureAmap, $eDistribution, $eCustomer, $deducted, $cSubscriptionDistributionMoved, $cSubscriptionDistributionShared);

			$rows .= \main\MailStructureUi::getAction($buttonLabel, $buttonUrl);
			$text .= $buttonLabel."\n".$buttonUrl."\n\n";

			$reason = self::getProducerReason($producer, basket: ($deducted or $cSubscriptionDistributionMoved->notEmpty()));

		}

		$text .= \main\MailStructureUi::toText($reason);

		return \main\MailStructureUi::formatRows($eStructureAmap, $title, $text, $rows, after: $reason);

	}

	/**
	 * Le report d'une livraison (`DistributionHolderLib::postponeDelivery()`), au nom du collectif comme
	 * le contenu du panier : à chaque adhérent prévenu, et en copie au bureau quand `$eCustomer` est
	 * vide, ce que seul le report du producteur envoie. `$by` dit qui reporte, le producteur
	 * (`producer`) ou le bureau (`amap`) : la phrase le nomme, et le mot facultatif est signé de lui.
	 * `$orders` compte les commandes de la boutique annulées, comme dans `getDeliveryCanceledMail()`.
	 *
	 * `$cSubscriptionDistribution` porte les paniers dont l'adhérent est titulaire. Celui qui ne fait qu'en
	 * partager (`$cSubscriptionDistributionShared`) ne lit rien d'un montant, qui est celui du titulaire. Le
	 * tour d'une alternance change souvent avec la date : chacun lit qui retire à la nouvelle.
	 *
	 * Les paniers « des deux dates » ne se disent que si la souscription en a déjà un ce jour-là (`received`).
	 */
	public static function getDeliveryPostponedMail(\structure\Structure $eStructureAmap, \structure\Structure $eStructureProducer, DistributionHolder $eDistributionHolder, Distribution $eDistributionHost, string $by, \selling\Customer $eCustomer = new \selling\Customer(), int $orders = 0, \Collection $cSubscriptionDistribution = new \Collection(), \Collection $cSubscriptionDistributionShared = new \Collection()): array {

		$values = [
			'amap' => encode($eStructureAmap['name']),
			'producer' => encode($eStructureProducer['name']),
			'date' => self::getDate($eDistributionHolder['distribution']),
			'host' => self::getDate($eDistributionHost)
		];

		$forBureau = $eCustomer->empty();

		if($forBureau or $eCustomer['firstName'] === NULL) {
			$hello = s("Bonjour,");
		} else {
			$hello = s("Bonjour {value},", encode($eCustomer['firstName']));
		}

		$valuesTitle = ['producer' => $eStructureProducer['name']] + $values;

		// Le bureau compte en livraisons du producteur, l'adhérent en paniers (décidé le 2026-12-08).
		if($forBureau) {
			$title = s("Livraison de {producer} reportée au {host}", $valuesTitle);
			$gesture = match($by) {
				'producer' => s("{producer} reporte sa livraison du {date} à la distribution du {host}.", $values),
				'amap' => s("{amap} reporte la livraison de {producer} du {date} à la distribution du {host}.", $values)
			};
			$consequences = [
				self::isPostponedWithHosted($eDistributionHolder)
					? s("Les adhérents reçoivent ce jour-là les paniers des deux dates, et le montant de leur souscription ne change pas.")
					: s("Le montant des souscriptions ne change pas.")
			];
		} else {

			$title = s("Panier de {producer} reporté au {host}", $valuesTitle);

			$shared = $cSubscriptionDistributionShared->count();
			$valuesShared = ['holders' => self::getSharedNames($cSubscriptionDistributionShared, 'customer'), 'value' => $shared] + $values;

			$isHosted = fn(SubscriptionDistribution $eSubscriptionDistribution): bool => $eDistributionHolder['received'][$eSubscriptionDistribution['subscription']['id']]['hosted'];
			$isCollected = fn(SubscriptionDistribution $eSubscriptionDistribution): bool => $eSubscriptionDistribution['subscription']->getPickupCustomers($eDistributionHost['shopDate']['deliveryDate'])->offsetExists($eCustomer['id']);

			$consequences = [];

			if($cSubscriptionDistribution->notEmpty()) {

				$gesture = match($by) {
					'producer' => s("{producer} reporte votre panier du {date} au {host}.", $values),
					'amap' => s("{amap} reporte votre panier de {producer} du {date} au {host}.", $values)
				};

				$cSubscriptionDistributionCollected = $cSubscriptionDistribution->find($isCollected);
				$cSubscriptionDistributionSecond = $cSubscriptionDistribution->find(fn(SubscriptionDistribution $eSubscriptionDistribution) => $isCollected($eSubscriptionDistribution) === FALSE);

				$hosted = $cSubscriptionDistributionCollected->contains($isHosted);

				if($hosted) {
					$consequences[] = s("Vous recevez ce jour-là vos paniers des deux dates, et le montant de votre souscription ne change pas.");
				}

				if($cSubscriptionDistributionSecond->notEmpty()) {

					$valuesSecond = ['names' => self::getSharedNames($cSubscriptionDistributionSecond, 'customerSecond'), 'value' => $cSubscriptionDistributionSecond->count()];

					$consequences[] = ($cSubscriptionDistribution->count() === 1)
						? s("Ce jour-là, c'est à {names} de le retirer.", $valuesSecond)
						: p("Ce jour-là, c'est à {names} de retirer le panier que vous partagez.", "Ce jour-là, c'est à {names} de retirer les {value} paniers que vous partagez.", $valuesSecond['value'], $valuesSecond);

				}

				if($hosted === FALSE) {
					$consequences[] = s("Le montant de votre souscription ne change pas.");
				}

				if($shared > 0) {
					$consequences[] = p("Le panier que vous partagez avec {holders} est reporté aussi.", "Les {value} paniers que vous partagez avec {holders} sont reportés aussi.", $shared, $valuesShared);
				}

			} else {

				$gesture = match($by) {
					'producer' => p("{producer} reporte du {date} au {host} le panier que vous partagez avec {holders}.", "{producer} reporte du {date} au {host} les {value} paniers que vous partagez avec {holders}.", $shared, $valuesShared),
					'amap' => p("{amap} reporte du {date} au {host} le panier du producteur {producer} que vous partagez avec {holders}.", "{amap} reporte du {date} au {host} les {value} paniers du producteur {producer} que vous partagez avec {holders}.", $shared, $valuesShared)
				};

			}

			$cSubscriptionDistributionLeft = $cSubscriptionDistributionShared->find(fn(SubscriptionDistribution $eSubscriptionDistribution) => $isCollected($eSubscriptionDistribution) === FALSE);
			$cSubscriptionDistributionTurn = $cSubscriptionDistributionShared->find(fn(SubscriptionDistribution $eSubscriptionDistribution) => $eSubscriptionDistribution['subscription']['secondPickup'] === Subscription::ALTERNATE);

			if($cSubscriptionDistributionLeft->notEmpty()) {
				$consequences[] = p("Ce jour-là, c'est à {names} de le retirer.", "Ce jour-là, c'est à {names} de les retirer.", $cSubscriptionDistributionLeft->count(), ['names' => self::getSharedNames($cSubscriptionDistributionLeft, 'customer')]);
			} else if($cSubscriptionDistributionTurn->contains($isHosted)) {
				$consequences[] = s("Ce jour-là, c'est à vous de retirer les paniers des deux dates.");
			} else if($cSubscriptionDistributionTurn->notEmpty()) {
				$consequences[] = p("Ce jour-là, c'est à vous de le retirer.", "Ce jour-là, c'est à vous de les retirer.", $cSubscriptionDistributionTurn->count());
			}

		}

		if($orders > 0) {
			$consequences[] = self::getOrdersCanceled($orders, $values['producer'], $forBureau);
		}

		$before = $hello."\n\n".$gesture."\n".implode("\n", $consequences);

		$text = \main\MailStructureUi::toText($before)."\n\n";

		$rows = self::getTitle(encode($title));
		$rows .= \main\MailStructureUi::getText(nl2br($before));

		[$rows, $text] = self::addDeliveryMessage($rows, $text, $eDistributionHolder, ($by === 'producer') ? $values['producer'] : $values['amap']);

		if($forBureau) {
			$reason = s("Vous recevez ce message parce que vous gérez {value}.", $values['amap']);
		} else {

			// Qui ne retire rien à la nouvelle date y lirait une autre distribution que la sienne.
			$eDistributionButton = ($cSubscriptionDistribution->contains($isCollected) or $cSubscriptionDistributionShared->contains($isCollected))
				? $eDistributionHost
				: $eDistributionHolder['distribution'];

			$buttonLabel = s("Voir ma distribution");
			$buttonUrl = \Lime::getUrl().HomeUi::urlDistribution($eStructureAmap, $eDistributionButton['shopDate']['deliveryDate'], retired: self::isRetired($eCustomer));

			$rows .= \main\MailStructureUi::getAction($buttonLabel, $buttonUrl);
			$text .= $buttonLabel."\n".$buttonUrl."\n\n";

			$reason = self::getProducerReason($values['producer'], basket: $cSubscriptionDistribution->notEmpty());

		}

		$text .= \main\MailStructureUi::toText($reason);

		return \main\MailStructureUi::formatRows($eStructureAmap, $title, $text, $rows, after: $reason);

	}

	/**
	 * Le report d'une livraison par le bureau, au producteur dont la livraison change de jour : ses
	 * paniers passent à la date d'accueil, et ses ventes déjà créées (`sales`, compté par
	 * `DistributionHolderLib::fillPostpone()` avant le geste) sont annulées, comme ses commandes de la
	 * boutique (`orders`).
	 */
	public static function getDeliveryPostponedProducerMail(\structure\Structure $eStructureAmap, DistributionHolder $eDistributionHolder, Distribution $eDistributionHost): array {

		$eProducer = $eDistributionHolder['producer'];

		$values = [
			'amap' => encode($eStructureAmap['name']),
			'date' => self::getDate($eDistributionHolder['distribution']),
			'host' => self::getDate($eDistributionHost)
		];

		$title = s("{amap} reporte votre livraison du {date}", ['amap' => $eStructureAmap['name']] + $values);

		$consequences = [];

		if(self::isPostponedWithHosted($eDistributionHolder)) {
			$consequences[] = s("Les paniers des deux dates sont à livrer le {host}.", $values);
		}

		if($eDistributionHolder['sales'] > 0) {
			$consequences[] = s("Les ventes du {date} sont annulées et leurs paniers passent aux ventes du {host}.", $values);
		}

		if($eDistributionHolder['orders'] > 0) {
			$consequences[] = self::getOrdersCanceled($eDistributionHolder['orders'], encode($eProducer['producer']['name']), TRUE);
		}

		$before = s("Bonjour,")."\n\n".s("{amap} reporte votre livraison du {date} à la distribution du {host}.", $values)."\n".implode("\n", $consequences);

		$text = \main\MailStructureUi::toText($before)."\n\n";

		$rows = self::getTitle(encode($title));
		$rows .= \main\MailStructureUi::getText(nl2br($before));

		[$rows, $text] = self::addDeliveryMessage($rows, $text, $eDistributionHolder, $values['amap']);

		$buttonLabel = s("Voir mes distributions");
		$buttonUrl = \Lime::getUrl().ListUi::urlAmap($eProducer['producer'], $eProducer);

		$rows .= \main\MailStructureUi::getAction($buttonLabel, $buttonUrl);
		$text .= $buttonLabel."\n".$buttonUrl."\n\n";

		$reason = s("Vous recevez ce message parce que vous livrez des contrats de {value}.", $values['amap']);

		$text .= \main\MailStructureUi::toText($reason);

		return \main\MailStructureUi::formatRows($eStructureAmap, $title, $text, $rows, after: $reason);

	}

	/** Les commandes de la boutique annulées avec une livraison, au client ou au bureau. */
	private static function getOrdersCanceled(int $orders, string $producer, bool $forBureau): string {

		return $forBureau
			? p("{value} commande de la boutique est annulée.", "{value} commandes de la boutique sont annulées.", $orders)
			: p("Votre commande chez {producer} est annulée.", "Vos {value} commandes chez {producer} sont annulées.", $orders, ['producer' => $producer]);

	}

	/** Le mot laissé avec l'annulation ou le report, signé de celui qui l'a écrit, tel quel. */
	protected static function addDeliveryMessage(string $rows, string $text, DistributionHolder $eDistributionHolder, string $author): array {

		if($eDistributionHolder['message'] === NULL) {
			return [$rows, $text];
		}

		$label = s("Le mot de {value}", $author);
		$message = \util\TextUi::multiline($eDistributionHolder['message']);

		$rows .= \main\MailStructureUi::getPanel($label, $message);
		$text .= \main\MailStructureUi::toText($label)."\n".\main\MailStructureUi::toText($message)."\n\n";

		return [$rows, $text];

	}

	/**
	 * Le départ d'un producteur, au bureau, à l'adresse de l'AMAP (`ProducerLib::leave()`). Le titre dit le
	 * départ, le corps ce que le panneau de départ a pesé (`HeaderUi::leave()`), sans renommer le producteur.
	 * Une conséquence nulle n'est pas écrite, et un départ qui n'en a aucune le dit en une phrase.
	 *
	 * @param \Collection $cUserReferent Les référents qui n'ont plus de producteur à suivre
	 *  (`ReferentLib::getLastByProducer()`).
	 */
	public static function getProducerLeftMail(\structure\Structure $eStructureAmap, \structure\Structure $eStructureProducer, int $subscriptions, int $orders, int $holds, ?string $holdsFrom, \Collection $cUserReferent): array {

		$title = s("{producer} ne fait plus partie de l'AMAP", ['producer' => encode($eStructureProducer['name'])]);

		// L'objet n'est pas du HTML : le nom y passe tel quel, comme dans `getDistributionCreatedMail()`. « ne fait plus
		// partie » est l'état que dit le lexique de l'AMAP.
		$subject = s("{producer} ne fait plus partie de l'AMAP", ['producer' => $eStructureProducer['name']]);

		$consequences = [];

		if($subscriptions > 0) {
			$consequences[] = p("Il livre encore {value} souscription en cours, jusqu'à sa fin.", "Il livre encore {value} souscriptions en cours, jusqu'à leur fin.", $subscriptions);
		}

		if($orders > 0) {
			$consequences[] = p("Il livre encore la commande déjà passée dans la boutique.", "Il livre encore les {value} commandes déjà passées dans la boutique.", $orders);
		}

		if($holds > 0) {
			// La ligne du panneau de retrait (`ProducerUi::archive()`) : l'e-mail s'adresse au bureau, comme lui.
			$consequences[] = p("Il ne livrera pas la distribution du {date}, où il n'a aucun panier à livrer.", "Il ne livrera pas les {value} distributions à partir du {date}, où il n'a aucun panier à livrer.", $holds, ['date' => \util\DateUi::numeric($holdsFrom)]);
		}

		if($cUserReferent->notEmpty()) {

			$users = [];

			// `User::getName()` rend le nom déjà échappé, et `toText()` le rend brut à la version texte.
			foreach($cUserReferent as $eUser) {
				$users[] = $eUser->getName();
			}

			$last = array_pop($users);

			$consequences[] = ($users === [])
				? s("{user} n'est plus la personne référente d'aucun producteur.", ['user' => $last])
				: s("{list} et {last} ne sont plus les personnes référentes d'aucun producteur.", ['list' => implode(', ', $users), 'last' => $last]);

		}

		if($consequences === []) {
			$consequences[] = s("Ce départ ne touche aucune souscription en cours ni aucune distribution à venir.");
		}

		$before = s("Bonjour,")."\n\n".implode("\n", $consequences);

		$reason = s("Vous recevez ce message parce que vous gérez {value}.", encode($eStructureAmap['name']));

		// Le corps ne redit pas le départ, que porte le titre : la version texte, que `formatRows()` écrit sans
		// titre, le prend donc en tête pour rester lisible seule.
		$text = \main\MailStructureUi::toText($title)."\n\n";
		$text .= \main\MailStructureUi::toText($before)."\n\n";
		$text .= \main\MailStructureUi::toText($reason);

		$rows = self::getTitle($title);
		$rows .= \main\MailStructureUi::getText(nl2br($before));

		return \main\MailStructureUi::formatRows($eStructureAmap, $subject, $text, $rows, after: $reason);

	}

	/**
	 * La demande du bureau, à la structure qui livre. Le bouton mène à l'onglet Paramétrage de l'AMAP, où elle
	 * répond : c'est une lecture, le courriel ne vaut pas accord. Les limites que le corps énonce sont celles
	 * du code, `Contract::canCompose()` et le filtre des produits aux particuliers.
	 */
	public static function getManageRequestedMail(\structure\Structure $eStructureAmap, \structure\Structure $eStructureProducer, string $url): array {

		$title = s("{amap} demande à gérer vos contrats en votre nom", ['amap' => encode($eStructureAmap['name'])]);
		$subject = s("{amap} demande à gérer vos contrats en votre nom", ['amap' => $eStructureAmap['name']]);

		$before = s("Bonjour,")."\n\n";
		$before .= s("{amap} vous demande de laisser son bureau et vos référents gérer vos contrats dans l'AMAP. Ils pourront ajouter, modifier et retirer les produits de vos contrats, parmi ceux que vous vendez aux particuliers. Ils ne pourront pas modifier la fiche de ces produits, ni voir vos autres ventes, vos factures ou votre comptabilité.", ['amap' => encode($eStructureAmap['name'])])."\n\n";
		$before .= s("Vous pourrez retirer votre accord à tout moment.");

		return self::getManageProducerMail($eStructureAmap, $eStructureProducer, $title, $subject, $before, s("Répondre à la demande"), $url);

	}

	/**
	 * L'information de la reprise, à la structure dont les référents composaient déjà les contrats : le bureau
	 * reçoit le même droit sans qu'elle l'ait demandé, et le courriel le lui dit avant qu'elle le découvre.
	 */
	public static function getManageTakenOverMail(\structure\Structure $eStructureAmap, \structure\Structure $eStructureProducer, string $url): array {

		$title = s("{amap} peut désormais gérer vos contrats en votre nom", ['amap' => encode($eStructureAmap['name'])]);
		$subject = s("{amap} peut désormais gérer vos contrats en votre nom", ['amap' => $eStructureAmap['name']]);

		$before = s("Bonjour,")."\n\n";
		$before .= s("Vous aviez laissé vos référents gérer vos contrats dans l'AMAP. Le bureau a désormais le même droit. Avec vos référents, il peut ajouter, modifier et retirer les produits de vos contrats, parmi ceux que vous vendez aux particuliers. Personne à l'AMAP ne peut modifier la fiche de ces produits, ni voir vos autres ventes, vos factures ou votre comptabilité.")."\n\n";
		$before .= s("Vous pouvez retirer cette autorisation à tout moment. Les contrats déjà publiés vont alors à leur terme.");

		return self::getManageProducerMail($eStructureAmap, $eStructureProducer, $title, $subject, $before, s("Voir l'autorisation"), $url);

	}

	/**
	 * Le retrait de l'autorisation par le bureau, à la structure qui livre, qui n'en a pas fait le geste : le
	 * courriel nomme la personne du bureau. Le bouton mène à l'onglet Paramétrage, où la structure accorde de
	 * nouveau sans attendre de demande.
	 */
	public static function getManageRemovedMail(\structure\Structure $eStructureAmap, \structure\Structure $eStructureProducer, \user\User $eUser, string $url): array {

		$title = s("{amap} ne gère plus vos contrats en votre nom", ['amap' => encode($eStructureAmap['name'])]);
		$subject = s("{amap} ne gère plus vos contrats en votre nom", ['amap' => $eStructureAmap['name']]);

		$before = s("Bonjour,")."\n\n";
		$before .= s("{user}, du bureau de l'AMAP, a retiré l'autorisation de gérer vos contrats en votre nom. Les contrats déjà publiés vont à leur terme. Vous pouvez de nouveau autoriser l'AMAP.", ['user' => $eUser->getName()]);

		return self::getManageProducerMail($eStructureAmap, $eStructureProducer, $title, $subject, $before, s("Voir vos paramètres"), $url);

	}

	/** La forme des courriels de la gestion à la structure qui livre, celle de `getReferentCreatedMail()`. */
	private static function getManageProducerMail(\structure\Structure $eStructureAmap, \structure\Structure $eStructureProducer, string $title, string $subject, string $before, string $buttonLabel, string $url): array {

		$reason = s("Vous recevez ce message parce que {structure} livre {amap}.", ['structure' => encode($eStructureProducer['name']), 'amap' => encode($eStructureAmap['name'])]);

		// La version texte, que `formatRows()` écrit sans titre, le prend en tête pour rester lisible seule.
		$text = \main\MailStructureUi::toText($title)."\n\n";
		$text .= \main\MailStructureUi::toText($before)."\n\n";
		$text .= $buttonLabel."\n".$url."\n\n";
		$text .= \main\MailStructureUi::toText($reason);

		$rows = self::getTitle($title);
		$rows .= \main\MailStructureUi::getText(nl2br($before));
		$rows .= \main\MailStructureUi::getAction($buttonLabel, $url);

		return \main\MailStructureUi::formatRows($eStructureAmap, $subject, $text, $rows, after: $reason);

	}

	/**
	 * L'accord de la structure qui livre, au bureau qui avait demandé. Sans bouton, comme
	 * `getProducerLeftMail()` : le bureau n'a rien à faire, il compose désormais depuis le contrat.
	 * `$toRequester` faux quand le courriel va à l'adresse de l'AMAP, que la demande ne désigne pas.
	 */
	public static function getManageGrantedMail(\structure\Structure $eStructureAmap, \structure\Structure $eStructureProducer, string $requestedAt, bool $toRequester): array {

		$title = s("{producer} accepte que l'AMAP gère ses contrats en son nom", ['producer' => encode($eStructureProducer['name'])]);
		$subject = s("{producer} accepte que l'AMAP gère ses contrats en son nom", ['producer' => $eStructureProducer['name']]);

		$before = s("Bonjour,")."\n\n";
		$before .= $toRequester
			? s("{producer} a accepté la demande que vous avez faite le {date}.", ['producer' => encode($eStructureProducer['name']), 'date' => \util\DateUi::numeric($requestedAt, \util\DateUi::DATE)])
			: s("{producer} a accepté la demande faite le {date} par le bureau.", ['producer' => encode($eStructureProducer['name']), 'date' => \util\DateUi::numeric($requestedAt, \util\DateUi::DATE)]);
		$before .= ' '.s("Le bureau et les référents du producteur peuvent désormais gérer ses contrats avec les produits qu'il vend aux particuliers.");

		$reason = s("Vous recevez ce message parce que vous gérez {value}.", encode($eStructureAmap['name']));

		$text = \main\MailStructureUi::toText($title)."\n\n";
		$text .= \main\MailStructureUi::toText($before)."\n\n";
		$text .= \main\MailStructureUi::toText($reason);

		$rows = self::getTitle($title);
		$rows .= \main\MailStructureUi::getText(nl2br($before));

		return \main\MailStructureUi::formatRows($eStructureAmap, $subject, $text, $rows, after: $reason);

	}

	/**
	 * L'annulation d'une distribution par le bureau (G9-19 T4), au nom du collectif, à chaque adhérent
	 * qui y avait un panier, quand le bureau choisit de prévenir. Ses paniers du jour sont déduits.
	 *
	 * Un panier reporté sur cette date, par l'absence de l'adhérent ou par un report d'avant son
	 * retrait, part à la suivante de son contrat (G11-05), et l'e-mail la nomme :
	 * `$cSubscriptionDistributionMoved` porte ces paniers, chacun avec `eDistributionNext`. `$deducted`
	 * est faux quand ce sont ses seuls paniers du jour : rien ne lui est déduit.
	 *
	 * `$orders` compte ses commandes de la boutique, annulées avec la date (2026-12-22). Celui qui n'a
	 * qu'elles n'est pas forcément adhérent : il ne lit rien des paniers, et aucun bouton, la page de
	 * la distribution ne montrant que des paniers.
	 */
	public static function getDistributionCanceledMail(\structure\Structure $eStructureAmap, Distribution $eDistribution, \selling\Customer $eCustomer, bool $deducted = TRUE, \Collection $cSubscriptionDistributionMoved = new \Collection(), int $orders = 0, \Collection $cSubscriptionDistributionShared = new \Collection()): array {

		$date = self::getDate($eDistribution);

		$title = s("La distribution du {date} est annulée", ['date' => $date]);

		$consequences = [];

		if($deducted) {
			$consequences[] = s("Vos paniers de cette distribution sont déduits du montant de vos contrats.");
		}

		foreach($cSubscriptionDistributionMoved as $eSubscriptionDistribution) {
			$consequences[] = s("Votre panier du {from}, reporté sur cette date, passe au {date}.", [
				'from' => self::getDate($eSubscriptionDistribution['distribution']),
				'date' => self::getDate($eSubscriptionDistribution['eDistributionNext'])
			]);
		}

		$consequences = [...$consequences, ...self::getSharedConsequences($cSubscriptionDistributionShared)];

		if($orders > 0) {
			$consequences[] = p("Votre commande à la boutique est annulée.", "Vos {value} commandes à la boutique sont annulées.", $orders);
		}

		$hello = ($eCustomer['firstName'] === NULL) ? s("Bonjour,") : s("Bonjour {value},", encode($eCustomer['firstName']));

		$before = $hello."\n\n".s("{amap} annule la distribution du {date}.", ['amap' => encode($eStructureAmap['name']), 'date' => $date])."\n".implode("\n", $consequences);

		if($deducted === FALSE and $cSubscriptionDistributionMoved->empty() and $cSubscriptionDistributionShared->empty()) {
			return self::formatOrder($eStructureAmap, $title, $before, $orders);
		}

		$buttonLabel = s("Voir ma distribution");
		$buttonUrl = self::getCanceledUrl($eStructureAmap, $eDistribution, $eCustomer, $deducted, $cSubscriptionDistributionMoved, $cSubscriptionDistributionShared);

		$reason = s("Vous recevez ce message parce qu'un panier vous attendait à cette distribution.");

		$text = \main\MailStructureUi::toText($before)."\n\n";
		$text .= $buttonLabel."\n".$buttonUrl."\n\n";
		$text .= \main\MailStructureUi::toText($reason);

		$rows = self::getTitle($title);
		$rows .= \main\MailStructureUi::getText(nl2br($before));
		$rows .= \main\MailStructureUi::getAction($buttonLabel, $buttonUrl);

		return \main\MailStructureUi::formatRows($eStructureAmap, $title, $text, $rows, after: $reason);

	}

	/** L'e-mail de qui n'a qu'une commande de la boutique à la date : son texte et sa raison, sans bouton. */
	private static function formatOrder(\structure\Structure $eStructureAmap, string $title, string $before, int $orders): array {

		$reason = self::getOrderReason($orders);

		$rows = self::getTitle($title);
		$rows .= \main\MailStructureUi::getText(nl2br($before));

		$text = \main\MailStructureUi::toText($before)."\n\n";
		$text .= \main\MailStructureUi::toText($reason);

		return \main\MailStructureUi::formatRows($eStructureAmap, $title, $text, $rows, after: $reason);

	}

	/**
	 * Le bouton d'une annulation mène là où le panier sera : la distribution où part le seul panier qui
	 * reste, si cette personne l'y retire, la date annulée sinon, sur la page que garde l'adhérent sorti de l'AMAP.
	 */
	private static function getCanceledUrl(\structure\Structure $eStructureAmap, Distribution $eDistribution, \selling\Customer $eCustomer, bool $deducted, \Collection $cSubscriptionDistributionMoved, \Collection $cSubscriptionDistributionShared): string {

		$cSubscriptionDistribution = new \Collection()
			->mergeCollection($cSubscriptionDistributionMoved, reindex: FALSE)
			->mergeCollection($cSubscriptionDistributionShared, reindex: FALSE);

		$eDistributionButton = $eDistribution;

		if($deducted === FALSE and $cSubscriptionDistribution->contains(fn(SubscriptionDistribution $eSubscriptionDistribution) => $eSubscriptionDistribution['eDistributionNext']->empty()) === FALSE) {

			foreach($cSubscriptionDistribution as ['subscription' => $eSubscription, 'eDistributionNext' => $eDistributionNext]) {

				if($eSubscription->getPickupCustomers($eDistributionNext['shopDate']['deliveryDate'])->offsetExists($eCustomer['id'])) {
					$eDistributionButton = $eDistributionNext;
					break;
				}

			}

		}

		return \Lime::getUrl().HomeUi::urlDistribution($eStructureAmap, $eDistributionButton['shopDate']['deliveryDate'], retired: self::isRetired($eCustomer));

	}

	/**
	 * L'absence posée ou annulée sur un panier partagé, à celui des deux adhérents qui n'a pas fait le geste
	 * (`SubscriptionDistributionLib::getSharedMails()`). Le geste vient de l'autre adhérent, du producteur, ou d'un
	 * référent, qui agit pour l'AMAP. Rien d'un montant, qui est celui du titulaire.
	 *
	 * Le tour d'une alternance change souvent avec la date : chacun lit qui retire là où le panier se trouve désormais.
	 */
	public static function getAbsenceSharedMail(\structure\Structure $eStructureAmap, SubscriptionDistribution $eSubscriptionDistribution, Distribution $eDistributionHost, \selling\Customer $eCustomer, string $status): array {

		$eSubscription = $eSubscriptionDistribution['subscription'];
		$eDistribution = $eSubscriptionDistribution['distribution'];
		$eStructureProducer = $eSubscription['contract']['producer']['producer'];

		$isHolder = $eCustomer->is($eSubscription['customer']);
		$eCustomerPartner = $isHolder ? $eSubscription['customerSecond'] : $eSubscription['customer'];

		$values = [
			'author' => encode($eStructureProducer->canManage() ? $eStructureProducer['name'] : $eStructureAmap['name']),
			'partner' => encode($eCustomerPartner->getName()),
			'contract' => encode($eSubscription['contract']['name']),
			'date' => self::getDate($eDistribution)
		];

		if($eDistributionHost->notEmpty()) {
			$values['host'] = self::getDate($eDistributionHost);
		}

		$valuesTitle = ['producer' => $eStructureProducer['name']] + $values;

		$hello = ($eCustomer['firstName'] === NULL)
			? s("Bonjour,")
			: s("Bonjour {value},", encode($eCustomer['firstName']));

		$consequences = [];

		if($status === SubscriptionDistribution::ABSENT) {

			$gesture = $eCustomerPartner->canPublic()
				? s("{partner} a posé une absence pour le {date} sur le panier du contrat {contract} que vous partagez.", $values)
				: s("{author} a posé une absence pour le {date} sur le panier du contrat {contract} que vous partagez avec {partner}.", $values);

			if($eDistributionHost->empty()) {
				$title = s("Panier partagé du {date} annulé · {producer}", $valuesTitle);
				$consequences[] = s("Vous n'avez pas à retirer ce panier ce jour-là.");
			} else {
				$title = s("Panier partagé du {date} reporté au {host} · {producer}", $valuesTitle);
				$consequences[] = s("Le panier est reporté au {host}.", $values);
			}

			$eDistributionPickup = $eDistributionHost;

		} else {

			$gesture = $eCustomerPartner->canPublic()
				? s("{partner} a annulé l'absence du {date} sur le panier du contrat {contract} que vous partagez.", $values)
				: s("{author} a annulé l'absence du {date} sur le panier du contrat {contract} que vous partagez avec {partner}.", $values);

			$title = s("Panier partagé du {date} rétabli · {producer}", $valuesTitle);
			$consequences[] = $eDistributionHost->empty()
				? s("Le panier est de nouveau prévu ce jour-là.")
				: s("Le panier reporté au {host} revient au {date}.", $values);

			$eDistributionPickup = $eDistribution;

		}

		$isPickup = fn(Distribution $eDistributionRead): bool => $eSubscription->getPickupCustomers($eDistributionRead['shopDate']['deliveryDate'])->offsetExists($eCustomer['id']);

		if(
			$eSubscription['secondPickup'] === Subscription::ALTERNATE and
			$eDistributionPickup->notEmpty()
		) {
			$consequences[] = $isPickup($eDistributionPickup)
				? s("Ce jour-là, c'est à vous de le retirer.")
				: s("Ce jour-là, c'est à {partner} de le retirer.", $values);
		}

		$before = $hello."\n\n".$gesture."\n".implode("\n", $consequences);

		// Qui ne retire rien où le panier se trouve désormais y lirait une autre distribution que la sienne.
		$eDistributionButton = ($eDistributionPickup->notEmpty() and $isPickup($eDistributionPickup))
			? $eDistributionPickup
			: ($isPickup($eDistribution) ? $eDistribution : $eDistributionHost);

		$buttonLabel = s("Voir ma distribution");
		$buttonUrl = \Lime::getUrl().HomeUi::urlDistribution($eStructureAmap, $eDistributionButton['shopDate']['deliveryDate'], retired: self::isRetired($eCustomer));

		$reason = self::getProducerReason(encode($eStructureProducer['name']), basket: $isHolder);

		$rows = self::getTitle(encode($title));
		$rows .= \main\MailStructureUi::getText(nl2br($before));
		$rows .= \main\MailStructureUi::getAction($buttonLabel, $buttonUrl);

		$text = \main\MailStructureUi::toText($before)."\n\n";
		$text .= $buttonLabel."\n".$buttonUrl."\n\n";
		$text .= \main\MailStructureUi::toText($reason);

		return \main\MailStructureUi::formatRows($eStructureAmap, $title, $text, $rows, after: $reason);

	}

	/** Ce que l'annulation change aux paniers dont le lecteur est le second adhérent, sans un montant, qui est celui du titulaire. */
	private static function getSharedConsequences(\Collection $cSubscriptionDistributionShared): array {

		$cSubscriptionDistributionMoved = $cSubscriptionDistributionShared->find(fn(SubscriptionDistribution $eSubscriptionDistribution) => $eSubscriptionDistribution['eDistributionNext']->notEmpty());
		$cSubscriptionDistributionLeft = $cSubscriptionDistributionShared->find(fn(SubscriptionDistribution $eSubscriptionDistribution) => $eSubscriptionDistribution['eDistributionNext']->empty());

		$consequences = [];

		if($cSubscriptionDistributionLeft->notEmpty()) {
			$consequences[] = p("Vous n'avez pas à retirer ce jour-là le panier que vous partagez avec {holders}.", "Vous n'avez pas à retirer ce jour-là les {value} paniers que vous partagez avec {holders}.", $cSubscriptionDistributionLeft->count(), [
				'holders' => self::getSharedNames($cSubscriptionDistributionLeft, 'customer'),
				'value' => $cSubscriptionDistributionLeft->count()
			]);
		}

		foreach($cSubscriptionDistributionMoved as $eSubscriptionDistribution) {
			$consequences[] = s("Le panier du {from} que vous partagez avec {holder}, reporté sur cette date, passe au {date}.", [
				'from' => self::getDate($eSubscriptionDistribution['distribution']),
				'holder' => encode($eSubscriptionDistribution['subscription']['customer']->getName()),
				'date' => self::getDate($eSubscriptionDistribution['eDistributionNext'])
			]);
		}

		return $consequences;

	}

	/** Les titulaires (`customer`) ou les seconds adhérents (`customerSecond`) de ces paniers partagés, chacun nommé une fois. */
	private static function getSharedNames(\Collection $cSubscriptionDistributionShared, string $property): string {

		$names = [];

		foreach($cSubscriptionDistributionShared as $eSubscriptionDistribution) {
			$eCustomer = $eSubscriptionDistribution['subscription'][$property];
			$names[$eCustomer['id']] = encode($eCustomer->getName());
		}

		return ($names === []) ? '' : SubscriptionPaymentUi::getList(array_values($names));

	}

	/** Si une des souscriptions dont le panier est reporté en a déjà un à la nouvelle date. */
	private static function isPostponedWithHosted(DistributionHolder $eDistributionHolder): bool {
		return array_any($eDistributionHolder['received'], fn(array $received) => $received['hosted']);
	}

	private static function getProducerReason(string $producer, bool $basket): string {
		return $basket
			? s("Vous recevez ce message parce que vous avez souscrit à un contrat du producteur {value}.", $producer)
			: s("Vous recevez ce message parce que vous partagez un contrat du producteur {value}.", $producer);
	}

	private static function getOrderReason(int $orders): string {
		return p("Vous recevez ce message parce que vous avez passé une commande pour cette distribution.", "Vous recevez ce message parce que vous avez passé des commandes pour cette distribution.", $orders);
	}

	private static function getOrderProducerReason(): string {
		return s("Vous recevez ce message parce que des clients vous ont passé commande à la boutique pour cette distribution.");
	}

	/**
	 * La même annulation, au producteur qui livrait des paniers ou des commandes ce jour-là, au nom du
	 * collectif. `$deducted` compte ses paniers du jour que l'annulation déduit et `$moved` ceux qui,
	 * reportés sur cette date, passent à la suivante de leur contrat (G11-05) : chacun se dit tel qu'il
	 * est traité. `$orders` compte ses commandes de la boutique, annulées.
	 */
	public static function getDistributionCanceledProducerMail(\structure\Structure $eStructureAmap, Producer $eProducer, Distribution $eDistribution, int $deducted, int $moved, int $orders = 0): array {

		$eStructureProducer = $eProducer['producer'];
		$amap = encode($eStructureAmap['name']);
		$date = self::getDate($eDistribution);

		$title = s("{amap} annule la distribution du {date}", ['amap' => $eStructureAmap['name'], 'date' => $date]);

		$consequences = [];

		if($deducted > 0) {
			$consequences[] = ($moved > 0)
				? s("Vos autres livraisons de ce jour sont déduites du montant des contrats.")
				: s("Vos livraisons de ce jour sont déduites du montant des contrats.");
		}

		if($moved > 0) {
			$consequences[] = p("La livraison reportée sur cette date passe à la distribution suivante de son contrat.", "Les {value} livraisons reportées sur cette date passent à la distribution suivante de leur contrat.", $moved);
		}

		if($orders > 0) {
			$consequences[] = p("{value} commande de la boutique est annulée.", "{value} commandes de la boutique sont annulées.", $orders);
		}

		$before = s("Bonjour,")."\n\n".s("{amap} annule la distribution du {date}.", ['amap' => $amap, 'date' => $date])."\n".implode("\n", $consequences);

		$buttonLabel = s("Voir mes distributions");
		$buttonUrl = \Lime::getUrl().ListUi::urlAmap($eStructureProducer, $eProducer);

		$reason = ($deducted + $moved > 0)
			? s("Vous recevez ce message parce que vous livrez des contrats de {value}.", $amap)
			: self::getOrderProducerReason();

		$text = \main\MailStructureUi::toText($before)."\n\n";
		$text .= $buttonLabel."\n".$buttonUrl."\n\n";
		$text .= \main\MailStructureUi::toText($reason);

		$rows = self::getTitle(encode($title));
		$rows .= \main\MailStructureUi::getText(nl2br($before));
		$rows .= \main\MailStructureUi::getAction($buttonLabel, $buttonUrl);

		return \main\MailStructureUi::formatRows($eStructureAmap, $title, $text, $rows, after: $reason);

	}

	/**
	 * Le déplacement d'une distribution par le bureau (G10-12), au nom du collectif, à chaque personne
	 * qui y est attendue, quand le bureau choisit de prévenir. Le jour quitté n'a plus de distribution à
	 * lui : il arrive en date, et prend l'année quand le nouveau jour la porte. `NULL` quand le jour
	 * reste et que seul change le lieu ou le créneau.
	 *
	 * `$eDistributionBefore` porte le lieu et le créneau d'avant, vide quand ils restent.
	 *
	 * `$returned` : la distribution revient à son jour prévu au départ, et l'e-mail ne nomme que lui.
	 *
	 * `$orders` compte ses commandes de la boutique et `$duties` ses permanences, qui suivent la date.
	 * Sans panier (`$basket`) ni permanence, l'e-mail ne parle que des commandes et n'a pas de bouton,
	 * comme à l'annulation.
	 */
	public static function getDistributionMovedMail(\structure\Structure $eStructureAmap, Distribution $eDistribution, ?string $deliveryDateBefore, \selling\Customer $eCustomer, bool $returned, bool $basket = TRUE, int $orders = 0, Distribution $eDistributionBefore = new Distribution(), int $duties = 0): array {

		$values = [
			'amap' => encode($eStructureAmap['name']),
			'before' => ($deliveryDateBefore === NULL) ? NULL : lcfirst(DistributionUi::getDayTitle($deliveryDateBefore, $eDistribution['withYear'])),
			'date' => self::getDate($eDistribution)
		];

		if($deliveryDateBefore === NULL) {
			$title = self::getPickupTitle($eDistributionBefore, $eDistribution, $values);
			$sentence = self::getPickupChanged($eDistributionBefore, $eDistribution, $values).'.';
		} else if($returned) {
			$title = s("La distribution a lieu le {date}, son jour prévu au départ", $values);
			$sentence = s("La distribution de {amap} a lieu le {date}, son jour prévu au départ.", $values);
		} else {
			$title = s("La distribution du {before} passe au {date}", $values);
			$sentence = s("{amap} déplace la distribution du {before} au {date}.", $values);
		}

		$before = self::getMovedBefore($eCustomer, $sentence, $basket, $orders, $duties);
		$facts = ($eDistributionBefore->empty()) ? [] : [self::getPickupFacts($eDistributionBefore, $eDistribution)];

		if($basket) {
			return self::formatMoved(
				$eStructureAmap, $title, $before, $facts,
				s("Vous recevez ce message parce qu'un panier vous attend à cette distribution."),
				s("Voir ma distribution"), \Lime::getUrl().HomeUi::urlDistribution($eStructureAmap, $eDistribution['shopDate']['deliveryDate'], self::isRetired($eCustomer))
			);
		}

		if($duties > 0) {
			return self::formatMoved(
				$eStructureAmap, $title, $before, $facts,
				s("Vous recevez ce message parce que vous êtes de permanence à cette distribution."),
				s("Voir mes permanences"), \Lime::getUrl().VolunteerUi::url($eStructureAmap)
			);
		}

		return self::formatMoved($eStructureAmap, $title, $before, $facts, self::getOrderReason($orders));

	}

	/**
	 * Le nouveau créneau de plusieurs distributions, à la personne qui y a un panier, une commande ou une
	 * permanence : ses seules distributions touchées, réunies quand elles changent de la même façon. Quand
	 * une seule la concerne, l'e-mail est celui d'une distribution (`getDistributionMovedMail()`).
	 *
	 * `$basket`, `$orders` et `$duties` se lisent comme pour une seule distribution, sur l'ensemble.
	 */
	public static function getSlotCollectionMail(\structure\Structure $eStructureAmap, \Collection $cDistribution, \selling\Customer $eCustomer, bool $basket, int $orders, int $duties = 0): array {

		$distributions = $cDistribution->count();

		if($distributions === 1) {

			$eDistribution = $cDistribution->first();

			return self::getDistributionMovedMail($eStructureAmap, $eDistribution, NULL, $eCustomer, FALSE, $basket, $orders, $eDistribution['eDistributionBefore'], $duties);

		}

		$title = s("{value} distributions changent de créneau", $distributions);
		$sentence = s("{amap} change le créneau de {value} distributions.", ['amap' => encode($eStructureAmap['name']), 'value' => $distributions]);

		$before = self::getMovedBefore($eCustomer, $sentence, $basket, $orders, $duties);
		$facts = self::getSlotCollectionFacts($cDistribution);

		if($duties > 0) {
			$reason = ($basket or $orders > 0)
				? s("Vous recevez ce message parce qu'un panier, une commande ou une permanence vous attend à chacune de ces distributions.")
				: s("Vous recevez ce message parce que vous êtes de permanence à ces distributions.");
		} else {
			$reason = $basket
				? s("Vous recevez ce message parce qu'un panier ou une commande vous attend à chacune de ces distributions.")
				: s("Vous recevez ce message parce que vous avez passé des commandes pour ces distributions.");
		}

		if($basket) {
			return self::formatMoved(
				$eStructureAmap, $title, $before, $facts, $reason,
				s("Voir mes distributions"), \Lime::getUrl().HomeUi::urlDistribution($eStructureAmap, retired: self::isRetired($eCustomer))
			);
		}

		if($duties > 0) {
			return self::formatMoved(
				$eStructureAmap, $title, $before, $facts, $reason,
				s("Voir mes permanences"), \Lime::getUrl().VolunteerUi::url($eStructureAmap)
			);
		}

		return self::formatMoved($eStructureAmap, $title, $before, $facts, $reason);

	}

	/** Le changement de plusieurs créneaux, au producteur, comme `getDistributionMovedProducerMail()` pour une distribution. */
	public static function getSlotCollectionProducerMail(\structure\Structure $eStructureAmap, Producer $eProducer, \Collection $cDistribution, bool $basket): array {

		$distributions = $cDistribution->count();

		if($distributions === 1) {

			$eDistribution = $cDistribution->first();

			return self::getDistributionMovedProducerMail($eStructureAmap, $eProducer, $eDistribution, NULL, FALSE, $basket, $eDistribution['eDistributionBefore']);

		}

		$amap = encode($eStructureAmap['name']);

		$title = s("{amap} change le créneau de {value} distributions", ['amap' => $eStructureAmap['name'], 'value' => $distributions]);
		$sentence = s("{amap} change le créneau de {value} distributions.", ['amap' => $amap, 'value' => $distributions])."\n".s("Vos livraisons de ces jours y sont attendues.");

		$reason = $basket
			? s("Vous recevez ce message parce que vous livrez des contrats de {value}.", $amap)
			: s("Vous recevez ce message parce que des clients vous ont passé commande à la boutique pour ces distributions.");

		return self::formatMoved(
			$eStructureAmap, $title, s("Bonjour,")."\n\n".$sentence, self::getSlotCollectionFacts($cDistribution), $reason,
			s("Voir mes distributions"), \Lime::getUrl().ListUi::urlAmap($eProducer['producer'], $eProducer)
		);

	}

	/**
	 * Les distributions dont le créneau change, l'avant et le maintenant une fois pour toutes celles qui
	 * les partagent : cinquante distributions passées de la même heure à la même autre ne les répètent pas.
	 *
	 * @return array<int, array<int, array{string, string}>> un bloc de lignes par changement
	 */
	private static function getSlotCollectionFacts(\Collection $cDistribution): array {

		$changes = [];
		$dates = [];

		foreach($cDistribution as $eDistribution) {

			$facts = self::getPickupFacts($eDistribution['eDistributionBefore'], $eDistribution);
			$key = implode("\n", array_column($facts, 1));

			$changes[$key] = $facts;
			$dates[$key][] = self::getDate($eDistribution);

		}

		$blocks = [];

		foreach($changes as $key => $facts) {
			$blocks[] = [[p("Distribution", "Distributions", count($dates[$key])), implode('<br/>', $dates[$key])], ...$facts];
		}

		return $blocks;

	}

	/** Où reste un panier que le rétablissement ne ramène pas, pour son titulaire ou le second adhérent. */
	private static function getLeftConsequence(SubscriptionDistribution $eSubscriptionDistribution, \selling\Customer $eCustomer): string {

		$eCustomerHolder = $eSubscriptionDistribution['subscription']['customer'];
		$eDistributionNext = $eSubscriptionDistribution['eDistributionNext'];

		$arguments = [
			'from' => self::getDate($eSubscriptionDistribution['distribution']),
			'holder' => encode($eCustomerHolder->getName())
		];

		if($eDistributionNext->empty()) {
			return $eCustomerHolder->is($eCustomer)
				? s("Votre panier du {from} reste déduit du montant de votre contrat.", $arguments)
				: s("Le panier du {from} que vous partagez avec {holder} reste déduit du montant du contrat.", $arguments);
		}

		$arguments['date'] = self::getDate($eDistributionNext);

		return $eCustomerHolder->is($eCustomer)
			? s("Votre panier du {from} reste reporté au {date}.", $arguments)
			: s("Le panier du {from} que vous partagez avec {holder} reste reporté au {date}.", $arguments);

	}

	/**
	 * L'e-mail d'une distribution annulée puis rétablie, à qui l'annulation avait écrit
	 * (`DistributionLib::fillNotifiedRestored()`) : l'adhérent d'un panier (`$basket`), le second adhérent d'un
	 * panier partagé (`$cSubscriptionDistributionShared`), le client de la boutique, dont la commande reste
	 * annulée, et l'inscrit d'une permanence. Un panier reporté sur cette date et que l'annulation a envoyé
	 * ailleurs, ou déduit, n'y revient pas (`$cSubscriptionDistributionLeft`), et l'e-mail le dit.
	 */
	public static function getDistributionRestoredMail(\structure\Structure $eStructureAmap, Distribution $eDistribution, \selling\Customer $eCustomer, bool $basket, \Collection $cSubscriptionDistributionShared, \Collection $cSubscriptionDistributionLeft, int $orders, int $duties): array {

		$date = self::getDate($eDistribution);

		$consequences = [];

		if($basket) {
			$consequences[] = s("Vos paniers de cette distribution sont de nouveau comptés dans le montant de vos contrats.");
		}

		if($cSubscriptionDistributionShared->notEmpty()) {
			$consequences[] = p("Le panier que vous partagez avec {holders} est de nouveau servi ce jour-là.", "Les {value} paniers que vous partagez avec {holders} sont de nouveau servis ce jour-là.", $cSubscriptionDistributionShared->count(), [
				'holders' => self::getSharedNames($cSubscriptionDistributionShared, 'customer'),
				'value' => $cSubscriptionDistributionShared->count()
			]);
		}

		foreach($cSubscriptionDistributionLeft as $eSubscriptionDistribution) {
			$consequences[] = self::getLeftConsequence($eSubscriptionDistribution, $eCustomer);
		}

		if($duties > 0) {
			$consequences[] = p("Votre permanence a de nouveau lieu.", "Vos {value} permanences ont de nouveau lieu.", $duties);
		}

		if($orders > 0) {
			$consequences[] = p("Votre commande à la boutique reste annulée.", "Vos {value} commandes à la boutique restent annulées.", $orders);
		}

		$hello = ($eCustomer['firstName'] === NULL) ? s("Bonjour,") : s("Bonjour {value},", encode($eCustomer['firstName']));

		$title = s("La distribution du {date} est rétablie", ['date' => $date]);
		$before = $hello."\n\n".s("{amap} rétablit la distribution du {date}.", ['amap' => encode($eStructureAmap['name']), 'date' => $date])."\n".implode("\n", $consequences);

		if($basket or $cSubscriptionDistributionShared->notEmpty()) {
			return self::formatMoved(
				$eStructureAmap, $title, $before, [],
				$basket
					? s("Vous recevez ce message parce qu'un de vos contrats est servi à cette distribution.")
					: s("Vous recevez ce message parce que vous partagez un contrat servi à cette distribution."),
				s("Voir ma distribution"), \Lime::getUrl().HomeUi::urlDistribution($eStructureAmap, $eDistribution['shopDate']['deliveryDate'], self::isRetired($eCustomer))
			);
		}

		if($duties > 0) {
			return self::formatMoved(
				$eStructureAmap, $title, $before, [],
				s("Vous recevez ce message parce que vous êtes de permanence à cette distribution."),
				s("Voir mes permanences"), \Lime::getUrl().VolunteerUi::url($eStructureAmap)
			);
		}

		return self::formatMoved($eStructureAmap, $title, $before, [], self::getOrderReason($orders));

	}

	public static function getDistributionRestoredProducerMail(\structure\Structure $eStructureAmap, Producer $eProducer, Distribution $eDistribution, bool $basket, int $orders): array {

		$date = self::getDate($eDistribution);
		$amap = encode($eStructureAmap['name']);

		$consequences = [];

		if($basket) {
			$consequences[] = s("Vos livraisons de ce jour sont de nouveau comptées dans le montant des contrats.");
		}

		if($orders > 0) {
			$consequences[] = p("{value} commande de la boutique reste annulée.", "{value} commandes de la boutique restent annulées.", $orders);
		}

		return self::formatMoved(
			$eStructureAmap,
			s("{amap} rétablit la distribution du {date}", ['amap' => $eStructureAmap['name'], 'date' => $date]),
			s("Bonjour,")."\n\n".s("{amap} rétablit la distribution du {date}.", ['amap' => $amap, 'date' => $date])."\n".implode("\n", $consequences),
			[],
			$basket ? s("Vous recevez ce message parce que vous livrez des contrats de {value}.", $amap) : self::getOrderProducerReason(),
			s("Voir mes distributions"), \Lime::getUrl().ListUi::urlAmap($eProducer['producer'], $eProducer)
		);

	}

	/** Ce qu'un adhérent ou un client lit avant le détail d'un déplacement : son bonjour, ce qui change, et ce qui ne change pas pour lui. */
	private static function getMovedBefore(\selling\Customer $eCustomer, string $sentence, bool $basket, int $orders, int $duties): string {

		$hello = ($eCustomer['firstName'] === NULL) ? s("Bonjour,") : s("Bonjour {value},", encode($eCustomer['firstName']));

		$duty = ($duties > 0) ? "\n".p("Votre permanence est maintenue.", "Vos {value} permanences sont maintenues.", $duties) : '';

		if($basket === FALSE and $orders === 0) {
			return $hello."\n\n".$sentence.$duty;
		}

		if($basket === FALSE) {
			$consequence = p("Votre commande à la boutique vous y attend, et rien ne change à son montant.", "Vos {value} commandes à la boutique vous y attendent, et rien ne change à leur montant.", $orders);
		} else if($orders > 0) {
			$consequence = p("Vos produits et votre commande à la boutique vous y attendent, et rien ne change à leur montant.", "Vos produits et vos {value} commandes à la boutique vous y attendent, et rien ne change à leur montant.", $orders);
		} else {
			$consequence = s("Vos produits vous y attendent, et rien ne change à leur montant.");
		}

		return $hello."\n\n".$sentence."\n".$consequence.$duty;

	}

	/** L'adhérent sorti que son contrat sert encore : de son espace, il ne garde que le tableau de bord. */
	private static function isRetired(\selling\Customer $eCustomer): bool {
		return ($eCustomer['status'] === \selling\Customer::INACTIVE);
	}

	/**
	 * L'e-mail d'un déplacement : son texte, un bloc de lignes par changement de lieu ou de créneau
	 * (`$facts`), son bouton, que n'a pas un client sans panier, et sa raison.
	 */
	private static function formatMoved(\structure\Structure $eStructureAmap, string $title, string $before, array $facts, string $reason, ?string $buttonLabel = NULL, ?string $buttonUrl = NULL): array {

		$text = \main\MailStructureUi::toText($before)."\n\n";

		$rows = self::getTitle(encode($title));
		$rows .= \main\MailStructureUi::getText(nl2br($before));

		foreach($facts as $items) {
			$text .= implode("\n", \main\MailStructureUi::getItemsLines($items))."\n\n";
			$rows .= \main\MailStructureUi::getItems($items);
		}

		if($buttonLabel !== NULL) {
			$text .= $buttonLabel."\n".$buttonUrl."\n\n";
			$rows .= \main\MailStructureUi::getAction($buttonLabel, $buttonUrl);
		}

		$text .= \main\MailStructureUi::toText($reason);

		return \main\MailStructureUi::formatRows($eStructureAmap, $title, $text, $rows, after: $reason);

	}

	/** Le titre de l'e-mail d'un adhérent quand la distribution garde son jour et change de lieu ou de créneau. */
	private static function getPickupTitle(Distribution $eDistributionBefore, Distribution $eDistribution, array $values): string {

		$point = $eDistribution->hasPointChanged($eDistributionBefore);
		$slot = $eDistribution->hasSlotChanged($eDistributionBefore);

		if($point and $slot) {
			return s("La distribution du {date} change de lieu et de créneau", $values);
		}

		if($point) {
			return s("La distribution du {date} change de lieu", $values);
		}

		return s("La distribution du {date} change de créneau", $values);

	}

	/** Le même changement, dit au nom de l'AMAP et sans point final : la phrase des deux e-mails et le titre de celui du producteur. */
	private static function getPickupChanged(Distribution $eDistributionBefore, Distribution $eDistribution, array $values): string {

		$point = $eDistribution->hasPointChanged($eDistributionBefore);
		$slot = $eDistribution->hasSlotChanged($eDistributionBefore);

		if($point and $slot) {
			return s("{amap} change le lieu et le créneau de la distribution du {date}", $values);
		}

		if($point) {
			return s("{amap} change le lieu de la distribution du {date}", $values);
		}

		return s("{amap} change le créneau de la distribution du {date}", $values);

	}

	/**
	 * Ce qui change du lieu et du créneau, avant puis maintenant. D'une distribution à plusieurs points, celui
	 * qui change d'heure se nomme et les autres se taisent : l'e-mail ne part qu'à ceux qui s'y rendent
	 * (`DistributionLib::preparePointSlot()`).
	 */
	private static function getPickupFacts(Distribution $eDistributionBefore, Distribution $eDistribution): array {

		$ePointMoved = $eDistribution->getPointMoved($eDistributionBefore);

		if($ePointMoved->notEmpty() and $eDistribution['cPoint']->count() > 1) {

			$getValue = fn(Distribution $e): string => DistributionUi::getPointLine($ePointMoved).'<br/>'.(DistributionUi::getPointSlotValue($e, $e['cPoint'][$ePointMoved['id']]) ?? s("Aucun créneau"));

			return [
				[s("Avant"), $getValue($eDistributionBefore)],
				[s("Maintenant"), $getValue($eDistribution)]
			];

		}

		$point = $eDistribution->hasPointChanged($eDistributionBefore);
		$slot = $eDistribution->hasSlotChanged($eDistributionBefore);

		return [
			[s("Avant"), self::getPickupValue($eDistributionBefore, $point, $slot)],
			[s("Maintenant"), self::getPickupValue($eDistribution, $point, $slot)]
		];

	}

	/** Des points à des heures différentes portent chacun la leur (`DistributionUi::getPointsLines()`), même quand le lieu reste. */
	private static function getPickupValue(Distribution $eDistribution, bool $point, bool $slot): string {

		$slotShared = $eDistribution->hasSlotShared();

		$lines = ($point or $slotShared === FALSE) ? DistributionUi::getPointsLines($eDistribution) : [];

		if($slot and $slotShared) {
			$lines[] = DistributionUi::getSlotValue($eDistribution) ?? s("Aucun créneau");
		}

		return implode('<br/>', $lines);

	}

	/**
	 * Le même déplacement, au producteur qui livre des paniers ce jour-là, au nom du collectif. Celui
	 * qui n'y a que des commandes de la boutique (`$basket` faux) les a déjà parmi ses ventes.
	 */
	public static function getDistributionMovedProducerMail(\structure\Structure $eStructureAmap, Producer $eProducer, Distribution $eDistribution, ?string $deliveryDateBefore, bool $returned, bool $basket = TRUE, Distribution $eDistributionBefore = new Distribution()): array {

		$values = [
			'amap' => encode($eStructureAmap['name']),
			'before' => ($deliveryDateBefore === NULL) ? NULL : lcfirst(DistributionUi::getDayTitle($deliveryDateBefore, $eDistribution['withYear'])),
			'date' => self::getDate($eDistribution)
		];

		$valuesTitle = ['amap' => $eStructureAmap['name']] + $values;

		if($deliveryDateBefore === NULL) {
			$title = self::getPickupChanged($eDistributionBefore, $eDistribution, $valuesTitle);
			$sentence = self::getPickupChanged($eDistributionBefore, $eDistribution, $values).".\n".s("Vos livraisons de ce jour y sont attendues.");
		} else if($returned) {
			$title = s("La distribution de {amap} a lieu le {date}, son jour prévu au départ", $valuesTitle);
			$sentence = s("La distribution de {amap} a lieu le {date}, son jour prévu au départ.", $values)."\n".s("Vos livraisons de ce jour y sont attendues, et vos ventes déjà créées reviennent à cette date.");
		} else {
			$title = s("{amap} déplace la distribution du {before} au {date}", $valuesTitle);
			$sentence = s("{amap} déplace la distribution du {before} au {date}.", $values)."\n".s("Vos livraisons de ce jour y sont attendues, et vos ventes déjà créées suivent la nouvelle date.");
		}

		$reason = $basket
			? s("Vous recevez ce message parce que vous livrez des contrats de {value}.", $values['amap'])
			: self::getOrderProducerReason();

		$facts = ($eDistributionBefore->empty()) ? [] : [self::getPickupFacts($eDistributionBefore, $eDistribution)];

		return self::formatMoved(
			$eStructureAmap, $title, s("Bonjour,")."\n\n".$sentence, $facts, $reason,
			s("Voir mes distributions"), \Lime::getUrl().ListUi::urlAmap($eProducer['producer'], $eProducer)
		);

	}

	/**
	 * La permanence qu'une distribution annulée retire (G9-19 T4), à la personne inscrite, au nom du
	 * collectif. Toujours envoyé : le poste disparaît avec la date, et l'inscrit l'apprendrait sinon en
	 * venant pour rien.
	 */
	public static function getDutyCanceledMail(\structure\Structure $eStructureAmap, Duty $eDuty, \selling\Customer $eCustomer): array {

		$eDistribution = $eDuty['distribution'];

		$date = self::getDate($eDistribution);

		$hello = ($eCustomer['firstName'] === NULL) ? s("Bonjour,") : s("Bonjour {value},", encode($eCustomer['firstName']));

		$before = $hello."\n\n".s("La distribution du {date} est annulée, et la permanence que vous deviez y tenir n'a plus lieu.", ['date' => $date]);

		$reason = s("Vous recevez ce message parce que vous étiez de permanence à cette distribution.");

		$facts = self::getFacts($eDistribution, $eDuty);

		$text = \main\MailStructureUi::toText($before)."\n\n";
		$text .= \main\MailStructureUi::getItemsText($facts)."\n";
		$text .= \main\MailStructureUi::toText($reason);

		$rows = self::getTitle(s("Votre permanence n'a plus lieu"));
		$rows .= \main\MailStructureUi::getText(nl2br($before));
		$rows .= \main\MailStructureUi::getItems($facts);

		return \main\MailStructureUi::formatRows($eStructureAmap, s("Votre permanence du {date} n'a plus lieu", ['date' => $date]), $text, $rows, after: $reason);

	}

	/**
	 * Ce qui reste à régler pour une distribution (`RemindLib::remindPaymentByAmap()`) : ce qui manque
	 * à chaque cagnotte, avec la recharge en ligne quand le producteur l'ouvre, la somme du jour d'un
	 * contrat réglé à la distribution, puis
	 * sa cotisation selon le moyen qu'elle a annoncé. Annoncée par virement, la cotisation sort de la
	 * liste à apporter : une phrase, puis l'IBAN et le libellé en faits, que le virement recopie
	 * (planche glacon-9, thème 12, tour 3).
	 *
	 * La permanence s'y dit quand le rappel de permanence ne partira pas pour elle (H13).
	 *
	 * Le pied porte un lien par souscription citée, le rappel s'éteignant par souscription (H14).
	 */
	public static function getPaymentRemindMail(Distribution $eDistribution, \mail\Customize $eCustomize): array {

		$eDistribution->expects(['eConfiguration', 'recipient']);

		$reason = s("Vous recevez ce message parce que des règlements sont attendus à cette distribution.");

		return self::getCustomizedRemindMail(Configuration::CUSTOMIZE_REMIND_PAYMENT, $eDistribution, $eCustomize, ...self::getRemindFooter($reason, self::getPaymentLinks($eDistribution)));

	}

	/**
	 * Un lien par souscription citée, le rappel des règlements et la relance des impayés s'éteignant
	 * ensemble, par souscription.
	 */
	protected static function getPaymentLinks(Distribution $eDistribution): array {

		$eStructureAmap = $eDistribution['eConfiguration']['amap'];
		$recipientLinks = $eDistribution['recipient']['links'];

		$links = [];

		foreach($recipientLinks as $link) {

			$linkLabel = (count($recipientLinks) === 1) ?
				s("Ne plus recevoir ce rappel") :
				s("Ne plus recevoir ce rappel pour « {value} »", encode($link['subscription']['contract']['name']));

			$links[] = [$linkLabel, \Lime::getUrl().RemindUi::urlUnsubscribe($eStructureAmap, $link['unsubscribeKey'])];

		}

		return $links;

	}

	/** Le texte de l'e-mail des règlements : la liste, le virement de la cotisation, la permanence, et le bouton. */
	protected static function getPaymentParts(Distribution $eDistribution): array {

		$eDistribution->expects(['eConfiguration', 'recipient', 'daysBefore']);

		$eConfiguration = $eDistribution['eConfiguration'];
		$eStructureAmap = $eConfiguration['amap'];
		$recipient = $eDistribution['recipient'];
		$eCustomer = $recipient['customer'];

		$date = self::getDate($eDistribution);

		$when = match($eDistribution['daysBefore']) {
			0 => s("d'aujourd'hui, {date}", ['date' => $date]),
			1 => s("de demain, {date}", ['date' => $date]),
			default => s("du {date}", ['date' => $date])
		};

		$lines = [];

		// La recharge suit sa ligne, par son rang dans `$lines` : le lien dans l'e-mail, l'adresse en
		// clair dans le texte. Seules les cagnottes qui se rechargent en ligne en ont une.
		$refills = [];

		foreach($recipient['wallets'] as $eCustomerWallet) {

			$lines[] = s("Il manque {amount} dans votre cagnotte chez {producer}", [
				'amount' => \util\TextUi::money($eCustomerWallet['missingAt']),
				'producer' => encode($eCustomerWallet['structure']['name'])
			]);

			if($eCustomerWallet['refill']) {
				$refills[array_key_last($lines)] = \Lime::getUrl().WalletUi::urlRefill($eCustomerWallet, HomeUi::url($eStructureAmap), \Lime::getUrl());
			}

		}

		foreach($recipient['sales'] as $line) {

			$eSubscriptionFirst = $line['cSubscription']->first();
			$contracts = array_values(array_unique($line['cSubscription']->makeArray(fn(Subscription $eSubscription) => s("« {value} »", encode($eSubscription['contract']['name'])))));

			$lines[] = p("{amount} pour le contrat {contracts}, à régler à {producer}", "{amount} pour les contrats {contracts}, à régler à {producer}", count($contracts), [
				'amount' => \util\TextUi::money($line['sale']['owed']),
				'contracts' => SubscriptionPaymentUi::getList($contracts),
				'producer' => encode($eSubscriptionFirst['contract']['producer']['producer']['name'])
			]);

		}

		$eMembership = $recipient['eMembership'];
		$transfer = NULL;

		if($eMembership->notEmpty()) {

			$amount = \util\TextUi::money($eMembership['remaining']);
			$method = $eMembership['method']->empty() ? NULL : $eMembership['method']['fqn'];

			if($recipient['membershipTransfer']) {
				$transfer = s("Votre cotisation de {amount} n'est pas encore arrivée. Vous pouvez la virer à {amap}.", ['amount' => $amount, 'amap' => encode($eStructureAmap['name'])]);
			} else if($method === \payment\MethodLib::CHECK) {
				$lines[] = ($eConfiguration['membershipCheckOrder'] === NULL)
					? s("{amount} pour la cotisation, par chèque", ['amount' => $amount])
					: s("{amount} pour la cotisation, par chèque à l'ordre de {order}", ['amount' => $amount, 'order' => encode($eConfiguration['membershipCheckOrder'])]);
			} else {
				$lines[] = s("{amount} pour la cotisation, à régler auprès du bureau", ['amount' => $amount]);
			}

		}

		$duty = NULL;

		if($recipient['cDuty']->notEmpty()) {

			$duties = $recipient['cDuty']->makeArray(fn(Duty $eDuty) => encode($eDuty['name']));
			$slot = DistributionUi::getSlotValue($eDistribution);

			$duty = ($slot === NULL)
				? p("Vous êtes aussi de permanence au poste {duty}.", "Vous êtes aussi de permanence aux postes {duty}.", count($duties), ['duty' => SubscriptionPaymentUi::getList($duties)])
				: p("Vous êtes aussi de permanence au poste {duty}, {slot}.", "Vous êtes aussi de permanence aux postes {duty}, {slot}.", count($duties), ['duty' => SubscriptionPaymentUi::getList($duties), 'slot' => $slot]);

		}

		$rows = '';
		$text = [];

		if($lines !== []) {

			$items = [];
			$itemsText = [];

			foreach($lines as $index => $line) {

				$items[] = isset($refills[$index])
					? $line.'<br/><a href="'.encode($refills[$index]).'">'.s("Recharger en ligne").'</a>'
					: $line;

				$itemsText[] = '- '.\main\MailStructureUi::toText($line).(isset($refills[$index]) ? "\n".'  '.s("Recharger en ligne")."\n".'  '.$refills[$index] : '');

			}

			$rows .= \main\MailStructureUi::getText('<ul style="margin: 0;"><li>'.implode('</li><li>', $items).'</li></ul>');
			$text[] = implode("\n", $itemsText);

		}

		if($transfer !== NULL) {

			$facts = [
				[s("IBAN"), encode(MembershipUi::getIban($eConfiguration['membershipIban']))],
				[s("Libellé"), encode(MembershipUi::getTransferLabel($eConfiguration['membershipTransferLabel'], $eCustomer))]
			];

			$rows .= \main\MailStructureUi::getText($transfer);
			$rows .= \main\MailStructureUi::getItems($facts);

			$text[] = \main\MailStructureUi::toText($transfer)."\n".implode("\n", \main\MailStructureUi::getItemsLines($facts));

		}

		if($duty !== NULL) {
			$rows .= \main\MailStructureUi::getText($duty);
			$text[] = \main\MailStructureUi::toText($duty);
		}

		$buttonLabel = s("Voir ma distribution");
		$buttonUrl = \Lime::getUrl().HomeUi::urlDistribution($eStructureAmap, $eDistribution['shopDate']['deliveryDate'], self::isRetired($eCustomer));

		return [
			[
				'customer' => self::getCustomerHello($eCustomer),
				'structure' => encode($eStructureAmap['name']),
				'date' => $when,
				'payments' => encode(implode("\n\n", $text)),
				'link' => encode($buttonLabel."\n".$buttonUrl)
			],
			[
				'payments' => $rows,
				'link' => \main\MailStructureUi::getAction($buttonLabel, $buttonUrl)
			]
		];

	}

	/**
	 * Ce qui reste impayé une semaine après une distribution (`RemindLib::remindUnpaidByAmap()`) : la
	 * vente ou la facture de chaque producteur, puis chaque échéance d'un contrat réglé par un
	 * échéancier, dans l'ordre où elles sont échues. L'adhérent qui a réglé entre-temps lit pourquoi
	 * il reçoit tout de même le message : son producteur ne l'a pas encore noté.
	 *
	 * Le pied porte un lien par souscription citée, comme le rappel d'avant la date, dont l'extinction
	 * vaut pour les deux.
	 */
	public static function getUnpaidRemindMail(Distribution $eDistribution, \mail\Customize $eCustomize): array {

		$eDistribution->expects(['eConfiguration', 'recipient']);

		$reason = s("Vous recevez ce message parce que des règlements restent attendus après cette distribution.");

		return self::getCustomizedRemindMail(Configuration::CUSTOMIZE_REMIND_UNPAID, $eDistribution, $eCustomize, ...self::getRemindFooter($reason, self::getPaymentLinks($eDistribution)));

	}

	/**
	 * Le texte de la relance des impayés : la liste de ce qui reste dû, et le bouton vers l'onglet Règlements, ou
	 * vers l'accueil de qui est sorti de l'AMAP, où tout se lit.
	 */
	protected static function getUnpaidParts(Distribution $eDistribution): array {

		$eDistribution->expects(['eConfiguration', 'recipient']);

		$eStructureAmap = $eDistribution['eConfiguration']['amap'];
		$recipient = $eDistribution['recipient'];

		$lines = [];

		foreach($recipient['payers'] as $line) {

			$ePayer = $line['payer'];
			$producer = encode($line['cSubscription']->first()['contract']['producer']['producer']['name']);
			$contracts = array_values(array_unique($line['cSubscription']->makeArray(fn(Subscription $eSubscription) => s("« {value} »", encode($eSubscription['contract']['name'])))));

			$lines[] = match($ePayer::class) {
				\selling\Sale::class => p("{amount} pour le contrat {contracts}, à régler à {producer}", "{amount} pour les contrats {contracts}, à régler à {producer}", count($contracts), [
					'amount' => \util\TextUi::money($ePayer['owed']),
					'contracts' => SubscriptionPaymentUi::getList($contracts),
					'producer' => $producer
				]),
				\selling\Invoice::class => p("{amount} pour le contrat {contracts}, facture {number}, à régler à {producer}", "{amount} pour les contrats {contracts}, facture {number}, à régler à {producer}", count($contracts), [
					'amount' => \util\TextUi::money($ePayer['owed']),
					'contracts' => SubscriptionPaymentUi::getList($contracts),
					'number' => encode($ePayer['number']),
					'producer' => $producer
				])
			};

		}

		foreach($recipient['payments'] as $eSubscriptionPayment) {

			$eSubscription = $eSubscriptionPayment['subscription'];

			$lines[] = s("{amount} pour le contrat « {contract} », échéance du {date}, à régler à {producer}", [
				'amount' => \util\TextUi::money($eSubscriptionPayment['amount']),
				'contract' => encode($eSubscription['contract']['name']),
				'date' => ContractWaitingUi::getDay($eSubscriptionPayment['dueAt']),
				'producer' => encode($eSubscription['contract']['producer']['producer']['name'])
			]);

		}

		$buttonLabel = s("Voir mes règlements");
		$buttonUrl = \Lime::getUrl().(self::isRetired($recipient['customer']) ? HomeUi::url($eStructureAmap) : HomeUi::urlSpace($eStructureAmap, 'payment'));

		return [
			[
				'customer' => self::getCustomerHello($recipient['customer']),
				'structure' => encode($eStructureAmap['name']),
				'date' => self::getDate($eDistribution),
				'payments' => encode(implode("\n", array_map(fn(string $line) => '- '.\main\MailStructureUi::toText($line), $lines))),
				'link' => encode($buttonLabel."\n".$buttonUrl)
			],
			[
				'payments' => \main\MailStructureUi::getText('<ul style="margin: 0;"><li>'.implode('</li><li>', $lines).'</li></ul>'),
				'link' => \main\MailStructureUi::getAction($buttonLabel, $buttonUrl)
			]
		];

	}

	/** Le texte du rappel de permanence : la distribution, le lieu, le créneau et le poste, puis le bouton. */
	protected static function getDutyParts(Duty $eDuty): array {

		$eDuty->expects(['eConfiguration', 'eCustomer', 'distribution', 'name']);

		$eStructureAmap = $eDuty['eConfiguration']['amap'];
		$facts = self::getFacts($eDuty['distribution'], $eDuty);

		$buttonLabel = s("Voir mes permanences");
		$buttonUrl = \Lime::getUrl().VolunteerUi::url($eStructureAmap);

		return [
			[
				'customer' => self::getCustomerHello($eDuty['eCustomer']),
				'structure' => encode($eStructureAmap['name']),
				'date' => self::getDate($eDuty['distribution']),
				'duty' => encode($eDuty['name']),
				'facts' => encode(implode("\n", \main\MailStructureUi::getItemsLines($facts))),
				'link' => encode($buttonLabel."\n".$buttonUrl)
			],
			[
				'facts' => \main\MailStructureUi::getItems($facts),
				'link' => \main\MailStructureUi::getAction($buttonLabel, $buttonUrl)
			]
		];

	}

	/** Le prénom quand la fiche le porte, sinon le nom : « Bonjour @customer, ». */
	protected static function getCustomerHello(\selling\Customer $eCustomer): string {
		return encode($eCustomer['firstName'] ?? $eCustomer->getName());
	}

	/**
	 * La note de pied d'un rappel : sa raison, puis ses liens de désinscription. La version texte écrit
	 * chaque adresse sous son libellé, que `toText()` perdrait.
	 *
	 * @param list<array{0: string, 1: string}> $links le libellé et l'adresse de chaque lien
	 * @return array{0: string, 1: string} le pied en HTML, puis en texte
	 */
	protected static function getRemindFooter(string $reason, array $links): array {

		$footer = $reason;
		$footerText = \main\MailStructureUi::toText($reason);

		foreach($links as [$linkLabel, $linkUrl]) {
			$footer .= '<br/><a href="'.encode($linkUrl).'" style="color: inherit;">'.$linkLabel.'</a>';
			$footerText .= "\n".\main\MailStructureUi::toText($linkLabel)."\n".$linkUrl;
		}

		return [$footer, $footerText];

	}

	/**
	 * Un e-mail de la page Rappels aux adhérents, sur le texte que le bureau a écrit quand il en a écrit
	 * un. L'envoi passe le pied ; l'aperçu montré au bureau s'en passe toujours, parce que les liens de
	 * désinscription y sont signés pour un adhérent (`RemindLib::getUnsubscribeKey()`).
	 */
	public static function getCustomizedRemindMail(string $type, \Element $e, \mail\Customize $eCustomize, ?string $footer = NULL, ?string $footerText = NULL): array {

		[$subject, $template] = self::getCustomizeDefault($type);

		if($eCustomize->notEmpty()) {

			$template = $eCustomize['template'];

			if($eCustomize['subject'] !== NULL) {
				$subject = $eCustomize['subject'];
			}

		}

		return \mail\CustomizeUi::getMail(
			$e['eConfiguration']['amap'],
			$subject,
			$template,
			self::getCustomizeValues($type, $e),
			self::getCustomizeBlocks($type, $e),
			$footer,
			$footerText
		);

	}

	public static function getCustomizeTitle(string $type): string {

		return match($type) {
			Configuration::CUSTOMIZE_REMIND_DISTRIBUTION => s("Personnaliser l'e-mail de la distribution"),
			Configuration::CUSTOMIZE_REMIND_PAYMENT => s("Personnaliser l'e-mail de ce qui reste à régler"),
			Configuration::CUSTOMIZE_REMIND_UNPAID => s("Personnaliser l'e-mail de relance des impayés"),
			Configuration::CUSTOMIZE_REMIND_DUTY => s("Personnaliser l'e-mail de rappel de permanence")
		};

	}

	public static function getCustomizeVariables(string $type): array {

		return match($type) {
			Configuration::CUSTOMIZE_REMIND_DISTRIBUTION => [
				'customer' => s("Prénom de l'adhérent, ou son nom"),
				'structure' => s("Nom de l'AMAP"),
				'date' => s("Date de la distribution"),
				'content' => s("Le point de retrait, le créneau et ce que l'adhérent retire ou peut commander chez chaque producteur, en tableaux, sur une ligne seule"),
				'link' => s("Le bouton vers la distribution, sur une ligne seule")
			],
			Configuration::CUSTOMIZE_REMIND_PAYMENT => [
				'customer' => s("Prénom de l'adhérent, ou son nom"),
				'structure' => s("Nom de l'AMAP"),
				'date' => s("Date de la distribution, précédée de « du », ou de « d'aujourd'hui » ou « de demain » quand c'est le cas"),
				'payments' => s("Ce qui reste à régler, en liste, sur une ligne seule"),
				'link' => s("Le bouton vers la distribution, sur une ligne seule")
			],
			Configuration::CUSTOMIZE_REMIND_UNPAID => [
				'customer' => s("Prénom de l'adhérent, ou son nom"),
				'structure' => s("Nom de l'AMAP"),
				'date' => s("Date de la distribution"),
				'payments' => s("Les règlements attendus, en liste, sur une ligne seule"),
				'link' => s("Le bouton vers les règlements de l'adhérent, sur une ligne seule")
			],
			Configuration::CUSTOMIZE_REMIND_DUTY => [
				'customer' => s("Prénom de l'adhérent, ou son nom"),
				'structure' => s("Nom de l'AMAP"),
				'date' => s("Date de la distribution"),
				'duty' => s("Nom du poste"),
				'facts' => s("La distribution, le point de retrait, le créneau et le poste, en tableau, sur une ligne seule"),
				'link' => s("Le bouton vers les permanences, sur une ligne seule")
			]
		};

	}

	public static function getCustomizeValues(string $type, \Element $e): array {
		return self::getCustomizeParts($type, $e)[0];
	}

	public static function getCustomizeBlocks(string $type, \Element $e): array {
		return self::getCustomizeParts($type, $e)[1];
	}

	/** Les variables, encodées pour le HTML, puis les blocs d'un e-mail : les deux se calculent ensemble. */
	protected static function getCustomizeParts(string $type, \Element $e): array {

		return match($type) {
			Configuration::CUSTOMIZE_REMIND_DISTRIBUTION => self::getDistributionParts($e),
			Configuration::CUSTOMIZE_REMIND_PAYMENT => self::getPaymentParts($e),
			Configuration::CUSTOMIZE_REMIND_UNPAID => self::getUnpaidParts($e),
			Configuration::CUSTOMIZE_REMIND_DUTY => self::getDutyParts($e)
		};

	}

	public static function getCustomizeDefault(string $type): array {

		return match($type) {
			Configuration::CUSTOMIZE_REMIND_DISTRIBUTION => [
				s("Votre distribution du @date"),
				s("Bonjour @customer,

Voici ce qui vous concerne à la distribution du @date.

@content

@link")
			],
			Configuration::CUSTOMIZE_REMIND_PAYMENT => [
				s("À régler pour la distribution @date"),
				s("Bonjour @customer,

Voici ce qu'il vous reste à régler pour la distribution @date.

@payments

@link")
			],
			Configuration::CUSTOMIZE_REMIND_UNPAID => [
				s("Encore à régler pour la distribution du @date"),
				s("Bonjour @customer,

La distribution du @date est passée, et voici ce qui reste à régler à vos producteurs.

@payments

Si vous avez déjà réglé, vous n'avez rien à faire, le producteur ne l'a pas encore noté.

@link")
			],
			Configuration::CUSTOMIZE_REMIND_DUTY => [
				s("Votre permanence du @date"),
				s("Bonjour @customer,

Vous tenez une permanence à la distribution du @date.

@facts

Si vous ne pouvez plus venir, prévenez-nous au plus vite en répondant à cet e-mail, pour que quelqu'un d'autre prenne le poste.

@link")
			]
		};

	}

	/**
	 * Au producteur, quand le bureau pose des dates et coche « Prévenir les producteurs »
	 * (`DistributionLib::notifyCreated()`). Aucun ne tient d'office une date neuve : l'e-mail lui dit la
	 * période et le mène à ses distributions, où il choisit les siennes. L'AMAP lui parle en son nom,
	 * comme à l'annonce d'un contrat publié (`ContractUi::getPublishedMail()`), et la réponse va au
	 * bureau. Les dates portent leur année : l'e-mail se lit parfois des mois avant elles.
	 */
	public static function getDistributionCreatedMail(\structure\Structure $eStructureAmap, Producer $eProducer, string $from, string $to): array {

		if($from === $to) {
			$intro = s("Bonjour,")."\n\n".s("{amap} organise une nouvelle distribution le {date}. Choisissez-la si vous la livrez.", [
				'amap' => encode($eStructureAmap['name']),
				'date' => lcfirst(DistributionUi::getDayTitle($from, TRUE))
			]);
		} else {
			$intro = s("Bonjour,")."\n\n".s("{amap} organise de nouvelles distributions du {from} au {to}. Choisissez celles que vous livrez.", [
				'amap' => encode($eStructureAmap['name']),
				'from' => lcfirst(DistributionUi::getDayTitle($from, TRUE)),
				'to' => lcfirst(DistributionUi::getDayTitle($to, TRUE))
			]);
		}

		$url = \Lime::getUrl().ListUi::urlAmap($eProducer['producer'], $eProducer);

		$rows = \main\MailStructureUi::getText(nl2br($intro));
		$rows .= \main\MailStructureUi::getAction(s("Choisir mes distributions"), $url);

		$text = \main\MailStructureUi::toText($intro)."\n\n".$url;

		$subject = ($from === $to)
			? s("Nouvelle distribution dans {amap}", ['amap' => $eStructureAmap['name']])
			: s("Nouvelles distributions dans {amap}", ['amap' => $eStructureAmap['name']]);

		return \main\MailStructureUi::formatRows($eStructureAmap, $subject, $text, $rows);

	}

	/**
	 * Au producteur dont le bureau vient d'archiver le contrat (`BalanceLib::sendProducer()`), au nom
	 * de l'AMAP, comme l'annonce de nouvelles distributions (`getDistributionCreatedMail()`), et la
	 * réponse va au bureau. Le contrat dit ce qu'il a livré et signé, puis ce que ses cagnottes n'ont
	 * pas réglé des distributions déjà livrées et ce qui reste à régler hors des cagnottes, quand il en
	 * reste, comme les chiffres du bilan, et mène à son bilan, qui détaille chaque adhérent : l'e-mail
	 * ne le recopie pas.
	 */
	public static function getContractBalanceMail(Contract $eContract, array $figures): array {

		$eStructureAmap = $eContract['producer']['amap'];
		$eStructureProducer = $eContract['producer']['producer'];

		$intro = s("Bonjour,")."\n\n".s("{amap} a archivé votre contrat « {contract} ». Voici son bilan.", [
			'amap' => encode($eStructureAmap['name']),
			'contract' => encode($eContract['name'])
		]);

		$after = s("Pour poser une question sur ce bilan au bureau, répondez à cet e-mail.");

		$lines = [
			s("{delivered} livrés sur {signed} signés", [
				'delivered' => \util\TextUi::money($figures['deliveredAmount']),
				'signed' => \util\TextUi::money($figures['signed'])
			])
		];

		if($figures['unpaid'] > 0.0) {
			$lines[] = s("{value} à régler sur les cagnottes", \util\TextUi::money($figures['unpaid']));
		}

		if($figures['owed'] > 0.0) {
			$lines[] = ($figures['unpaid'] === NULL) ? s("{value} à régler", \util\TextUi::money($figures['owed'])) : s("{value} à régler hors des cagnottes", \util\TextUi::money($figures['owed']));
		}

		$url = \Lime::getUrl().ContractUi::urlContract($eStructureProducer, $eContract, 'bilan');

		$rows = \main\MailStructureUi::getText(nl2br($intro));
		$rows .= \main\MailStructureUi::getPanel(encode($eContract['name']), implode('<br/>', $lines).'<br/>'.\main\MailStructureUi::linkTag($url).s("Voir le bilan").'</a>');
		$rows .= \main\MailStructureUi::getText($after);

		$text = \main\MailStructureUi::toText($intro)."\n\n".$eContract['name']."\n".implode("\n", $lines)."\n".$url."\n\n".$after;

		$subject = s("Le bilan de votre contrat « {contract} » dans {amap}", ['contract' => $eContract['name'], 'amap' => $eStructureAmap['name']]);

		return \main\MailStructureUi::formatRows($eStructureAmap, $subject, $text, $rows);

	}

}
?>
