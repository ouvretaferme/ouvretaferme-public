<?php
namespace amap;

/**
 * Ce qu'un adhérent voit de son AMAP : une carte par collectif sur l'accueil de son espace client,
 * et Mon espace, en onglets (`getTabs()`) : le tableau de bord et les Distributions vivent ici, chaque
 * autre onglet dans la classe de son domaine (`SubscriptionUi`, `SubscriptionPaymentUi`, `VolunteerUi`,
 * `MembershipUi`, `ProducerUi`).
 */
class HomeUi {

	/** L'origin d'une flèche de l'onglet Distributions (`data-ajax-origin`), que la page lit pour ne rendre que le deck. */
	const NEIGHBOUR = 'neighbour';

	public static function url(\structure\Structure $eStructure): string {
		return '/amap/'.$eStructure['id'];
	}

	/** L'entrée d'un compte dont la demande est acceptée : elle le rattache à la fiche du foyer, puis mène à `url()`. */
	public static function urlEnter(\structure\Structure $eStructure): string {
		return '/amap/'.$eStructure['id'].'/entrer';
	}

	/** Ce que lit qui suit un lien vers un collectif fermé sans y suivre de souscription (`CustomerLib::acceptSpace()`). */
	public static function urlClosed(\structure\Structure $eStructure): string {
		return '/amap/'.$eStructure['id'].'/collectif-ferme';
	}

	/**
	 * « Mon espace » depuis le site de l'AMAP, qui vit sur un autre domaine : l'adresse est absolue, et
	 * passe par la connexion, qui renvoie tout droit sur l'accueil une personne déjà connectée. Le site
	 * servi sous circuitscourts.fr y garde son visiteur, celui de son propre domaine l'envoie sur www.
	 */
	public static function urlSpaceAbsolute(\structure\Structure $eStructure): string {
		return \Lime::getHostUrl().'/user/log:form?redirect='.urlencode(\Lime::getHostUrl().self::url($eStructure));
	}

	/**
	 * L'adresse de chaque onglet de Mon espace (`CustomerLib::getSpace()`), que la rangée de tête (`getTabs()`) et
	 * la feuille du téléphone (`\structure\StructureAmapUi`) lisent l'une comme l'autre.
	 */
	public static function urlSpace(\structure\Structure $eStructure, string $page): string {

		return match($page) {
			'home' => self::url($eStructure),
			'distribution' => self::urlDistribution($eStructure),
			'contract' => SubscriptionUi::urlContracts($eStructure),
			'payment' => self::url($eStructure).'/reglements',
			'duty' => VolunteerUi::url($eStructure),
			'membership' => self::url($eStructure).'/adhesion',
			'discover' => self::url($eStructure).'/decouvrir',
		};

	}

	/**
	 * L'onglet Distributions, ouvert sur la prochaine distribution du foyer ou sur celle d'une date
	 * (`?date=AAAA-MM-JJ`), où mènent les flèches des voisines et le bouton des e-mails d'une date.
	 */
	public static function urlDistribution(\structure\Structure $eStructure, ?string $date = NULL, bool $retired = FALSE): string {
		return self::url($eStructure).($retired ? '' : '/distribution').($date === NULL ? '' : '?date='.urlencode($date));
	}

	/**
	 * Le nom de chaque onglet de Mon espace, pour la rangée de tête comme pour la feuille du téléphone. L'onglet
	 * Adhésion d'une AMAP qui ne demande pas de cotisation ne porte que la charte, et en prend le nom (`$fee`).
	 */
	public static function getSpaceLabel(string $page, bool $fee = TRUE): string {

		return match($page) {
			'home' => s("Tableau de bord"),
			'distribution' => s("Distributions"),
			'contract' => s("Contrats"),
			'payment' => s("Règlements"),
			'duty' => s("Permanences"),
			'membership' => $fee ? s("Adhésion") : s("Charte"),
			'discover' => s("Découvrir"),
		};

	}

	/**
	 * Des cartes plutôt qu'un tableau, retenu le 05/09 : presque toujours une seule AMAP par
	 * personne, et la forme de la liste des AMAP d'une ferme (`ListUi::getList()`).
	 */
	public function getList(\Collection $cCustomer): string {

		if($cCustomer->empty()) {
			return '';
		}

		$h = '<h2>'.\structure\StructureAmapUi::getText($cCustomer->first()['structure'], 'my', $cCustomer->count()).'</h2>';

		$h .= '<div class="util-cards util-cards-2 mb-2">';

			foreach($cCustomer as $eCustomer) {

				$eStructureAmap = $eCustomer['structure'];

				// Un objet qui n'a qu'une destination n'a pas de bouton : la carte reste le lien qu'elle
				// était, et ne devient un `<div>` que pour un référent, qui a deux destinations — un lien
				// ne peut pas en contenir d'autres.
				$referent = $eCustomer['isReferent'];

				$tag = $referent ? 'div' : 'a';

				$h .= '<'.$tag.($referent ? '' : ' href="'.self::url($eStructureAmap).'"').' class="util-deck">';

					$h .= \main\DesignUi::getDeckHeadVisual(ListUi::getRealLogo($eStructureAmap), encode($eStructureAmap['name']), ($eStructureAmap['legalCity'] !== NULL) ? \Asset::icon('geo-fill').' '.encode($eStructureAmap['legalCity']) : '', ($referent === FALSE) ? 'chevron-right' : '');

					if($referent) {

						$h .= '<div class="util-deck-band util-deck-band-doors util-deck-band-doors-2">';

							$h .= '<a href="'.self::url($eStructureAmap).'" class="btn btn-sm btn-amap-light">'.\Asset::icon('people-fill').' '.s("L'AMAP").'</a>';
							// Les producteurs du référent, que seul www sert
							$h .= '<a href="'.\user\PassageUi::url(\structure\StructureUi::urlAmapProducers($eStructureAmap)).'"'.\user\PassageUi::getNavigation().' class="btn btn-sm btn-amap-light">'.\Asset::icon('person-check').' '.s("Mes producteurs").'</a>';

						$h .= '</div>';

					}

				$h .= '</'.$tag.'>';

			}

		$h .= '</div>';

		return $h;

	}

	/**
	 * Les demandes d'adhésion faites à l'adresse du compte : une carte par AMAP, qui attend le bureau
	 * puis devient l'entrée. Même forme que les cartes de `getList()`, qu'elle précède et qu'elle
	 * rejoindra une fois le compte entré.
	 *
	 * La carte en attente n'est pas un lien, rien ne s'ouvrant derrière tant que le bureau n'a pas
	 * répondu. L'acceptée en est un, et sa bande dit le geste dans l'accent de ce qui reste à faire.
	 */
	public function getRequests(\Collection $cMembershipRequest): string {

		if($cMembershipRequest->empty()) {
			return '';
		}

		$h = '<h2>'.p("Ma demande d'adhésion", "Mes demandes d'adhésion", $cMembershipRequest->count()).'</h2>';

		$h .= '<div class="util-cards util-cards-2 mb-2">';

			foreach($cMembershipRequest as $eMembershipRequest) {

				$eStructureAmap = $eMembershipRequest['amap'];
				$open = $eStructureAmap->active();

				// Fermée, l'AMAP ne répond plus à une demande, et n'ouvre plus son espace à qui n'y est pas entré
				$accepted = ($open and $eMembershipRequest['status'] === MembershipRequest::ACCEPTED);
				$refused = ($eMembershipRequest['status'] === MembershipRequest::REFUSED);

				$link = ($accepted or ($refused and $eMembershipRequest->acceptCreate()));

				if($accepted) {
					$h .= '<a href="'.self::urlEnter($eStructureAmap).'" class="util-deck util-deck-accent-todo">';
				} else if($link) {
					$h .= '<a href="'.MembershipRequestUi::urlPublic($eStructureAmap).'" class="util-deck">';
				} else {
					$h .= '<div class="util-deck">';
				}

					if($refused) {
						$text = MembershipRequestUi::getRefusedAnswer($eMembershipRequest);
					} else if($open === FALSE) {
						$text = s("L'AMAP est fermée et ne prend plus d'adhésion.");
					} else if($accepted) {
						$text = s("Le bureau a accepté votre demande.");
					} else {
						$text = s("Demande envoyée le {value}, le bureau ne l'a pas encore acceptée.", \util\DateUi::numeric($eMembershipRequest['createdAt'], \util\DateUi::DATE));
					}

					$h .= \main\DesignUi::getDeckHeadVisual(ListUi::getRealLogo($eStructureAmap), encode($eStructureAmap['name']), $text, $link ? 'chevron-right' : '');

					if($refused and $eMembershipRequest['refusedReason'] !== NULL) {
						$h .= '<div class="util-deck-content">'.MembershipRequestUi::getRefusedMessage($eMembershipRequest).'</div>';
					}

					if($link) {
						$h .= '<div class="util-deck-band util-deck-band-state">'.($accepted ? s("Entrer dans l'AMAP") : s("Demander à adhérer")).'</div>';
					}

				$h .= $link ? '</a>' : '</div>';

			}

		$h .= '</div>';

		return $h;

	}

	/**
	 * Le titre de Mon espace, le même sur chacune de ses pages : leurs onglets le suivent dans la bande
	 * (`getTabs()`).
	 */
	public static function getTitle(): string {

		return \main\DesignUi::getPageHeader(s("Mon espace"));

	}

	/**
	 * Les onglets de Mon espace, une page par onglet, dans l'ordre du menu que le bandeau tient pour le
	 * connecté (`$data->amapMenus['amap-space']`, `CustomerLib::getSpace()`) : le tableau de bord ouvre
	 * l'espace, et les permanences et l'adhésion suivent quand l'AMAP les a. Rend les `.tab-item`, que la
	 * vue pose dans la bande (`mainTabs`), ou la chaîne vide pour un espace d'une seule page, qui ne fait
	 * pas d'onglet.
	 */
	public static function getTabs(\structure\Structure $eStructure, array $pages, string $selected): string {

		if(count($pages) < 2) {
			return '';
		}

		// Seul l'onglet Adhésion dépend de la configuration (`getSpaceLabel()`).
		$fee = in_array('membership', $pages, TRUE) ? $eStructure->conf(Configuration::class)->hasFeature('membership') : TRUE;

		$h = '';

		foreach($pages as $page) {

			$h .= '<a href="'.self::urlSpace($eStructure, $page).'" class="tab-item'.(($page === $selected) ? ' selected' : '').'">'.self::getSpaceLabel($page, $fee).'</a>';

		}

		return $h;

	}

	/**
	 * Le poste, puis, sur une date de plusieurs points, le point où il se tient et ses heures : la
	 * bande de la distribution range les paniers par point, et l'inscrit doit savoir sous lequel se
	 * présenter (G11-11).
	 */
	protected static function getDutyPlace(Volunteer $eVolunteer): string {

		$eDuty = $eVolunteer['duty'];

		$h = encode($eVolunteer['dutyName']);

		if($eDuty['ePoint']->notEmpty()) {
			$h .= ', '.DutyUi::getPointSlot($eDuty['distribution'], $eDuty['ePoint']);
		}

		return $h;

	}

	public static function getDistributionNeighboursId(): string {
		return 'amap-home-distribution-neighbours';
	}

	public static function getDistributionId(): string {
		return 'amap-home-distribution';
	}

	/**
	 * La distribution du foyer en tête de page, tous contrats réunis : ce que l'adhérent vient vérifier
	 * chaque semaine, sans ouvrir ses contrats un à un.
	 * Analogue : le pli de la fiche de distribution du producteur (`DistributionUi::getHeldDeck()`).
	 *
	 * Dans l'onglet Distributions, les deux distributions voisines se nomment par leur jour au-dessus du
	 * deck (`getSpaceDistribution()`). Chacune a son adresse (`urlDistribution()`), où le lien mène :
	 * le retour du navigateur ramène à la date d'avant.
	 *
	 * Une absence reste dans la liste, en bande d'état, avec sa date de report quand le contrat en
	 * donne une : la quantité laisse sa place à l'état, puisque rien n'est retiré ce jour-là.
	 */
	public function getDistribution(\structure\Structure $eStructure, Distribution $eDistribution, \Collection $cVolunteer, bool $retired = FALSE): string {

		if($eDistribution->empty()) {
			return '';
		}

		$h = '<div id="'.self::getDistributionId().'">';
			$h .= $this->getDistributionDeck($eStructure, $eDistribution, $cVolunteer, $retired);
		$h .= '</div>';

		return $h;

	}

	/**
	 * L'onglet Distributions : la distribution d'une date, la prochaine sans date, sous les flèches de ses
	 * deux voisines. Seul sur la page, le deck se borne à la largeur de lecture (`util-reading`) au lieu de
	 * s'étendre sur tout le contenu ; la réponse d'une flèche remplace le deck à l'intérieur de ce cadre.
	 *
	 * Quand plus aucune n'est à venir, l'onglet le dit et montre la dernière, d'où les flèches mènent aux autres.
	 */
	public function getSpaceDistribution(\structure\Structure $eStructure, Distribution $eDistribution, \Collection $cVolunteer): string {

		if($eDistribution->empty()) {
			return \main\DesignUi::getBlockEmpty(s("Aucune distribution"));
		}

		$h = '';

		if($eDistribution['hasUpcoming'] === FALSE) {
			$h .= \main\DesignUi::getBlockEmpty(s("Aucune distribution à venir"));
		}

		return $h.$this->getDistributionNeighbours($eStructure, $eDistribution).'<div class="util-reading">'.$this->getDistribution($eStructure, $eDistribution, $cVolunteer).'</div>';

	}

	/**
	 * Les deux distributions voisines de celle du deck. Le nœud se rend même vide dès qu'il y a une
	 * distribution, pour que la réponse d'une flèche trouve où poser les boutons de la date suivante.
	 */
	public function getDistributionNeighbours(\structure\Structure $eStructure, Distribution $eDistribution, bool $retired = FALSE): string {

		if($eDistribution->empty()) {
			return '';
		}

		$h = '<div id="'.self::getDistributionNeighboursId().'">';

			if($eDistribution['eDistributionPrevious']->notEmpty() or $eDistribution['eDistributionNext']->notEmpty()) {

				$h .= '<div class="flex-buttons mb-1">';
					if($eDistribution['eDistributionPrevious']->notEmpty()) {
						$h .= self::getDistributionNeighbour($eStructure, $eDistribution['eDistributionPrevious'], \Asset::icon('chevron-left').' '.self::getDistributionDay($eDistribution['eDistributionPrevious']), $retired);
					}
					if($eDistribution['eDistributionNext']->notEmpty()) {
						$h .= self::getDistributionNeighbour($eStructure, $eDistribution['eDistributionNext'], self::getDistributionDay($eDistribution['eDistributionNext']).' '.\Asset::icon('chevron-right'), $retired);
					}
				$h .= '</div>';

			}

		$h .= '</div>';

		return $h;

	}

	/**
	 * La carte de la distribution, son dépli et ses portes, que Mon espace pose au tableau de bord et dans l'onglet
	 * Distributions, et que l'espace client de circuitscourts.fr pose parmi ce qui vient.
	 */
	public function getDistributionDeck(\structure\Structure $eStructure, Distribution $eDistribution, \Collection $cVolunteer, bool $retired = FALSE): string {

		$date = $eDistribution['shopDate']['deliveryDate'];

		// Une date annulée garde son lieu, que le foyer reconnaît, et perd son créneau : personne n'y
		// est attendu.
		$canceled = ($eDistribution['status'] === Distribution::CANCELED);

		$cPoint = $eDistribution['cPointHome'];

		// Un seul point se dit en tête, avec son créneau. Plusieurs rangent chacun ses paniers sous son
		// nom et son créneau dans le dépli, et la tête ne garde que la date : y redire les noms doublerait
		// les bandes.
		$severalPoints = ($cPoint->count() > 1);

		$pointSlot = fn(\shop\Point $ePoint) => $canceled ? NULL : DistributionUi::getPointSlotValue($eDistribution, $ePoint);

		$h = '<div class="util-deck util-deck-lg util-deck-open">';

			if($canceled) {
				$title = '<span class="util-strikethrough">'.DistributionUi::getDistributionTitle($eDistribution).'</span> <span class="badge badge-canceled badge-dot">'.s("Annulée par l'AMAP").'</span>';
			} else {
				$title = DistributionUi::getDistributionTitle($eDistribution);
			}

			$text = ($severalPoints === FALSE) ? implode(' · ', array_filter([encode($cPoint->first()['name']), $pointSlot($cPoint->first())])) : '';

			$h .= \main\DesignUi::getDeckHeadVisual(\util\DateUi::calendar($date), $title, $text);

			if($cVolunteer->notEmpty()) {
				\Asset::css('amap', 'duty.css');

				$h .= '<div class="util-deck-band util-deck-band-state">';

					if($cVolunteer->count() === 1) {
						$h .= '<span><b>'.s("Vous êtes de permanence").'</b> · '.self::getDutyPlace($cVolunteer->first()).'</span>';
					} else {

						// Un poste par rang : joints par une virgule, deux postes se confondaient avec la
						// virgule qui sépare un poste de son point.
						$h .= '<b class="amap-duty-band-post">'.s("Vous êtes de permanence").'</b>';

						foreach($cVolunteer as $eVolunteer) {
							$h .= '<span class="amap-duty-band-post">'.self::getDutyPlace($eVolunteer).'</span>';
						}

					}

				$h .= '</div>';
			}

			$h .= '<div class="util-deck-fold">';

				foreach($cPoint as $ePoint) {

					if($severalPoints) {
						$h .= '<div class="util-deck-band"><span><b>'.encode($ePoint['name']).'</b>'.(($pointSlot($ePoint) === NULL) ? '' : ' · '.$pointSlot($ePoint)).'</span></div>';
					}

					$h .= self::getDistributionRows($eStructure, $ePoint['cSubscriptionDistribution'], $eDistribution['severalContracts'], $retired === FALSE);
					$h .= self::getDistributionOrders($eStructure, $ePoint['cSubscriptionOrder'], $retired === FALSE);

				}

			$h .= '</div>';

			$h .= self::getDistributionDoors($eDistribution['cSubscriptionDistribution'], $eDistribution['severalContracts']);

		$h .= '</div>';

		return $h;

	}

	/**
	 * Les paniers d'un point de retrait, une ligne par souscription, ou par produit commandé pour une
	 * commande par date. Le jour où l'adhérent reçoit plusieurs contrats, la ligne grise nomme le contrat
	 * devant le producteur, et le panier reste le titre du rang.
	 *
	 * Un produit sans image n'a pas de vignette : le disque gris de `getVignette()` n'en dit rien.
	 */
	protected static function getDistributionRows(\structure\Structure $eStructure, \Collection $cSubscriptionDistribution, bool $severalContracts, bool $link): string {

		$h = '';

		foreach($cSubscriptionDistribution as $eSubscriptionDistribution) {

			$eSubscription = $eSubscriptionDistribution['subscription'];

			[$open, $close] = self::getDistributionRowTags($eStructure, $eSubscription, $link);

			// Un panier que la date annulée a sorti du contrat : une ligne par souscription, qui
			// dit ce qu'elle retire du montant, quelle que soit la forme du contrat. Le titre de
			// la carte a déjà dit qui l'annule.
			if($eSubscriptionDistribution['withdrawn']) {

				$h .= $open.' class="util-deck-row util-deck-row-state">';
					// Une commande par date n'a pas de formule, donc pas de vignette à elle.
					if($eSubscription['contract']['profile'] === Contract::SEASON_BASKET and $eSubscription['product']['vignette'] !== NULL) {
						$h .= \product\ProductUi::getVignette($eSubscription['product'], '2.5rem', public: TRUE);
					}
					$h .= '<span class="util-deck-row-name">';
						$h .= encode(match($eSubscription['contract']['profile']) {
							Contract::SEASON_BASKET => $eSubscription['product']['name'],
							Contract::ORDER_BY_DATE => $eSubscription['contract']['name']
						}).'<br/>';
						// Le titre d'une commande par date est déjà le contrat.
						$h .= self::getDistributionProducer($eSubscription, ($severalContracts and $eSubscription['contract']['profile'] === Contract::SEASON_BASKET));
						$h .= self::getDistributionHolder($eSubscription);
					$h .= '</span>';
					$h .= '<span class="color-muted">'.s("déduit, {value} de moins", \util\TextUi::money($eSubscriptionDistribution['amountWithdrawn'])).'</span>';
				$h .= $close;

				continue;

			}

			// Une commande par date apporte une ligne par produit commandé ce jour-là, et ne
			// connaît pas l'absence.
			if($eSubscription['contract']['profile'] === Contract::ORDER_BY_DATE) {

				$productsLeft = $eSubscriptionDistribution['cSubscriptionDistributionProduct']->count();

				foreach($eSubscriptionDistribution['cSubscriptionDistributionProduct'] as $eSubscriptionDistributionProduct) {

					$productsLeft--;

					$h .= $open.' class="util-deck-row">';
						if($eSubscriptionDistributionProduct['product']['vignette'] !== NULL) {
							$h .= \product\ProductUi::getVignette($eSubscriptionDistributionProduct['product'], '2.5rem', public: TRUE);
						}
						$h .= '<span class="util-deck-row-name">';
							$h .= encode($eSubscriptionDistributionProduct['product']['name']).'<br/>';
							$h .= self::getDistributionProducer($eSubscription, $severalContracts);
							$h .= self::getDistributionHolder($eSubscription);
							// La somme est celle de la commande entière, elle se lit donc après son dernier produit.
							if($productsLeft === 0) {
								$h .= self::getDistributionDue($eSubscriptionDistribution);
								$h .= self::getDistributionDone($eSubscriptionDistribution);
							}
						$h .= '</span>';
						$h .= '<span>'.ContractProductUi::getQuantity($eSubscriptionDistributionProduct['product'], $eSubscriptionDistributionProduct['number'], times: TRUE).'</span>';
					$h .= $close;

				}

				continue;

			}

			// Le panier d'une distribution reportée par le producteur n'est pas là ce jour-là, comme
			// celui d'une absence, et un panier déduit porte toujours la date qui devait
			// l'accueillir : la ligne dit où il va.
			$absent = (
				$eSubscriptionDistribution['status'] === SubscriptionDistribution::ABSENT or
				$eSubscriptionDistribution['postponedTo']->notEmpty()
			);

			$h .= $open.' class="util-deck-row'.($absent ? ' util-deck-row-state' : '').'">';
				if($eSubscription['product']['vignette'] !== NULL) {
					$h .= \product\ProductUi::getVignette($eSubscription['product'], '2.5rem', public: TRUE);
				}
				$h .= '<span class="util-deck-row-name">';
					$h .= encode($eSubscription['product']['name']).'<br/>';
					$h .= self::getDistributionProducer($eSubscription, $severalContracts);
					$h .= self::getDistributionHolder($eSubscription);
					foreach($eSubscriptionDistribution['cSubscriptionDistributionHosted'] as $eSubscriptionDistributionHosted) {
						$arguments = ['value' => ContractProductUi::getQuantity($eSubscription['product'], $eSubscriptionDistributionHosted['quantity']), 'date' => lcfirst(DistributionUi::getDistributionTitle($eSubscriptionDistributionHosted['distribution']))];
						$h .= '<br/><span class="util-annotation">'.($eSubscriptionDistributionHosted['advanced']
							? p("dont {value} avancé du {date}", "dont {value} avancés du {date}", $eSubscriptionDistributionHosted['quantity'], $arguments)
							: p("dont {value} reporté du {date}", "dont {value} reportés du {date}", $eSubscriptionDistributionHosted['quantity'], $arguments)
						).'</span>';
					}
					$content = DistributionContentUi::getMemberContent($eSubscriptionDistribution);
					if($content !== NULL) {
						$h .= '<br/><span class="font-sm">'.\util\TextUi::multiline($content).'</span>';
					}
					$h .= self::getDistributionDue($eSubscriptionDistribution);
					$h .= $absent ? '' : self::getDistributionDone($eSubscriptionDistribution);
				$h .= '</span>';
				$h .= $absent ? '<span class="color-muted">'.self::getDistributionAbsence($eSubscriptionDistribution).'</span>' : '<span>'.ContractProductUi::getQuantity($eSubscription['product'], $eSubscriptionDistribution['quantity'], times: TRUE).'</span>';
			$h .= $close;

		}

		return $h;

	}

	/**
	 * Les commandes par date qui se passent encore pour ce jour, une ligne par souscription, sous les
	 * paniers du point où elle se retire. La ligne entière mène à la grille de la souscription : le
	 * chevron est la seule forme du geste et le verbe se lit dans la phrase (décidé le 2026-11-12),
	 * un mot en gras seul sur sa ligne se lisant comme un bouton.
	 */
	protected static function getDistributionOrders(\structure\Structure $eStructure, \Collection $cSubscriptionOrder, bool $link): string {

		$h = '';

		foreach($cSubscriptionOrder as $eSubscription) {

			[$open, $close] = self::getDistributionRowTags($eStructure, $eSubscription, $link);

			$h .= $open.' class="util-deck-row">';
				// Rien n'est commandé, donc aucun produit à montrer : l'icône du contrat tient la place de la
				// vignette, et le texte s'aligne sur celui des paniers.
				$h .= '<div class="util-icon util-icon-round util-icon-commercialisation">'.\Asset::icon('file-earmark-text').'</div>';
				$h .= '<span class="util-deck-row-name">';
					$h .= encode($eSubscription['contract']['name']).'<br/>';
					// Le titre est déjà le contrat.
					$h .= self::getDistributionProducer($eSubscription, FALSE);
					$h .= '<br/><span class="font-sm">'.s("Vous n'avez rien commandé pour cette date. Commandez jusqu'au {date} à {hour}.", [
						'date' => DistributionUi::getDayInSentence($eSubscription['orderUntil']),
						'hour' => substr($eSubscription['orderUntil'], 11, 5)
					]).'</span>';
				$h .= '</span>';
			$h .= $close;

		}

		return $h;

	}

	/** Un rang de la carte ouvre la fiche de sa souscription, qu'un adhérent sorti de l'AMAP n'ouvre plus (`$link`). */
	private static function getDistributionRowTags(\structure\Structure $eStructure, Subscription $eSubscription, bool $link): array {

		return $link
			? ['<a href="'.SubscriptionUi::urlSubscription($eStructure, $eSubscription).'"', '<span class="util-deck-arrow">'.\Asset::icon('chevron-right').'</span></a>']
			: ['<div', '</div>'];

	}

	protected static function getDistributionProducer(Subscription $eSubscription, bool $withContract): string {

		$producer = encode($eSubscription['contract']['producer']['producer']['name']);

		return '<span class="util-annotation">'.($withContract ? encode($eSubscription['contract']['name']).' · '.$producer : $producer).'</span>';

	}

	protected static function getDistributionHolder(Subscription $eSubscription): string {

		if($eSubscription['eCustomerHolder']->empty()) {
			return '';
		}

		return '<br/><span class="util-annotation">'.s("Souscription partagée avec {value}", encode($eSubscription['eCustomerHolder']->getName())).'</span>';

	}

	/** Ce qui se règle au producteur ce jour-là (`SaleLib::fillHomeDue()`), sous la ligne qui le porte. */
	protected static function getDistributionDue(SubscriptionDistribution $eSubscriptionDistribution): string {

		if($eSubscriptionDistribution['amountDue'] === NULL) {
			return '';
		}

		$producer = encode($eSubscriptionDistribution['subscription']['contract']['producer']['producer']['name']);

		return '<br/><span class="font-sm"><b>'.s("{value} à régler ce jour", \util\TextUi::money($eSubscriptionDistribution['amountDue'])).'</b> '.s("à {value}", $producer).'</span>';

	}

	/**
	 * Le panier que la feuille a noté retiré (`collected`), et sa vente réglée une fois la date passée
	 * (`SaleLib::fillHomeSettled()`). Un panier que personne n'a noté retiré ne se dit pas manqué : la feuille a pu
	 * rester vierge.
	 */
	protected static function getDistributionDone(SubscriptionDistribution $eSubscriptionDistribution): string {

		if($eSubscriptionDistribution['collected'] === FALSE and $eSubscriptionDistribution['settled'] === FALSE) {
			return '';
		}

		if($eSubscriptionDistribution['collected']) {
			$done = $eSubscriptionDistribution['settled'] ? s("Panier retiré et réglé") : s("Panier retiré");
		} else {
			$done = s("Panier réglé");
		}

		return '<br/><span class="font-sm color-success">'.\Asset::icon('check-lg').' '.$done.'</span>';

	}

	protected static function getDistributionNeighbour(\structure\Structure $eStructure, Distribution $eDistribution, string $label, bool $retired): string {

		$date = $eDistribution['shopDate']['deliveryDate'];

		// Une flèche change la date sans recharger l'onglet (`NEIGHBOUR`, vue `home.v.php`) ; ouverte dans un nouvel
		// onglet, son adresse rend l'onglet Distributions entier sur cette date. La page d'un adhérent sorti, qui
		// n'a pas d'onglet, se recharge en entier.
		$url = self::urlDistribution($eStructure, $date, $retired);
		$ajax = $retired ? '' : ' data-ajax="'.$url.'" data-ajax-method="get" data-ajax-origin="'.self::NEIGHBOUR.'"';

		return '<a href="'.$url.'"'.$ajax.' class="btn btn-outline-primary btn-sm">'.$label.'</a>';

	}

	/**
	 * Le jour court d'une voisine, « jeu. 5 nov », avec l'année quand elle n'est pas celle en cours. `lcfirst()`
	 * sur le nom du jour est la forme du package (`DistributionUi`), la table du cadriciel les rendant
	 * capitalisés.
	 */
	protected static function getDistributionDay(Distribution $eDistribution): string {

		$time = strtotime($eDistribution['shopDate']['deliveryDate']);

		$day = lcfirst(\util\DateUi::getDayNameShort((int)date('N', $time))).' '.(int)date('j', $time).' '.\util\DateUi::getMonthName((int)date('n', $time), type: 'short');

		return $eDistribution['withYear'] ? $day.' '.date('Y', $time) : $day;

	}

	/**
	 * « Je ne viendrai pas » ouvre le panneau d'absence de la ligne, une porte par souscription qui
	 * l'accepte : une absence se pose sur un engagement, et deux contrats du même jour en ont chacun
	 * une. L'absence posée, la même porte l'annule. Un jour à plusieurs contrats, chaque porte, même seule,
	 * nomme le contrat qu'elle quitte, le nom que la ligne grise du rang lui donne (décidé le 2026-11-11) : à
	 * côté de rangs qui nomment leur contrat, une porte muette ne dit pas lequel elle quitte. Deux portes qui quittent le même contrat le nomment
	 * aussi, suivi du produit, que le jour porte un autre contrat ou non. Les portes s'empilent sur toute
	 * la largeur (décidé le 2026-10-26) : leurs libellés ne diffèrent que par la fin, qui tombait au bas
	 * d'un bouton étroit dans la carte de l'espace client.
	 *
	 * Une porte fermée laisse sa raison à sa place (`SubscriptionDistributionLib::closeHomeDoors()`).
	 */
	protected static function getDistributionDoors(\Collection $cSubscriptionDistribution, bool $severalContracts): string {

		$cSubscriptionDistributionDoor = $cSubscriptionDistribution->find(fn(SubscriptionDistribution $eSubscriptionDistribution) => $eSubscriptionDistribution['absentDoor'] or $eSubscriptionDistribution['keepDoor']);

		$h = '';

		if($cSubscriptionDistributionDoor->notEmpty()) {

			$h .= '<div class="util-deck-band util-deck-band-doors util-deck-band-doors-1">';

				foreach($cSubscriptionDistributionDoor as $eSubscriptionDistribution) {

					[$url, $icon, $label] = $eSubscriptionDistribution['absentDoor']
						? [SubscriptionDistributionUi::urlAbsent($eSubscriptionDistribution), 'calendar-x', s("Je ne viendrai pas")]
						: [SubscriptionDistributionUi::urlKeep($eSubscriptionDistribution), 'calendar-check', s("Annuler l'absence")];

					if($severalContracts or $eSubscriptionDistribution['doorShared']) {
						$label .= ' · '.encode($eSubscriptionDistribution['subscription']['contract']['name']);

						if($eSubscriptionDistribution['doorShared']) {
							$label .= ' · '.encode($eSubscriptionDistribution['subscription']['product']['name']);
						}
					}

					$h .= '<a href="'.$url.'" class="btn btn-sm btn-commercialisation-light">'.\Asset::icon($icon).' '.$label.'</a>';

				}

			$h .= '</div>';

		}

		$refusals = [];
		$closed = [];

		foreach($cSubscriptionDistribution as $eSubscriptionDistribution) {

			$eSubscription = $eSubscriptionDistribution['subscription'];

			// La vente du jour ferme d'un coup tous les contrats qu'elle porte : une phrase les nomme ensemble.
			if($eSubscriptionDistribution['doorRefusal'] === 'sales') {

				$reason = SubscriptionDistributionUi::getDateBlocking($eSubscriptionDistribution['cSaleBlocking']);

				$closed[$reason] ??= ['cSale' => $eSubscriptionDistribution['cSaleBlocking'], 'contracts' => []];
				$closed[$reason]['contracts'][$eSubscription['contract']['id']] = encode($eSubscription['contract']['name']);

				continue;

			}

			$refusal = match($eSubscriptionDistribution['doorRefusal']) {
				'exhausted' => SubscriptionDistributionUi::getExhausted($eSubscription['contract'], $eSubscription['absencesAllowed']),
				'hosted' => SubscriptionDistributionUi::getHosted($eSubscriptionDistribution['cSubscriptionDistributionHosted']),
				'keepSales' => SubscriptionDistributionUi::getKeepBlocking($eSubscriptionDistribution['cSaleBlocking'], FALSE),
				NULL => NULL
			};

			if($refusal !== NULL) {
				$refusals[] = ($severalContracts ? '<b>'.encode($eSubscription['contract']['name']).'</b> · ' : '').$refusal;
			}

		}

		foreach($closed as ['cSale' => $cSale, 'contracts' => $contracts]) {
			$refusals[] = ($severalContracts ? '<b>'.SubscriptionPaymentUi::getList(array_values($contracts)).'</b> · ' : '').SubscriptionDistributionUi::getDateBlocking($cSale, count($contracts));
		}

		// Deux souscriptions d'un même contrat se ferment souvent pour la même raison.
		foreach(array_unique($refusals) as $refusal) {
			$h .= '<div class="util-deck-band"><span class="color-muted">'.$refusal.'</span></div>';
		}

		return $h;

	}

	/**
	 * Où va un panier qui ne se retire pas à sa date. `$named` se pose quand le nom du panier précède la
	 * phrase, qui ne dit alors pas une seconde fois « panier ».
	 */
	public static function getDistributionAbsence(SubscriptionDistribution $eSubscriptionDistribution, bool $named = FALSE): string {

		if($eSubscriptionDistribution['postponedTo']->empty()) {
			return s("absence posée");
		}

		$eDistributionPostponed = $eSubscriptionDistribution['postponedTo'];
		$day = \util\DateUi::numeric($eDistributionPostponed['shopDate']['deliveryDate'], $eDistributionPostponed['withYear'] ? \util\DateUi::DATE : \util\DateUi::DAY_MONTH);

		// La date que le bureau propose au producteur ne se nomme pas tant qu'il ne l'a pas acceptée
		// (G9-21 T2), qu'elle accueille un panier retenu ou une absence reportée avec lui.
		if($eSubscriptionDistribution->isPostponedToProposed()) {
			return ($eSubscriptionDistribution['status'] === SubscriptionDistribution::ABSENT)
				? s("absence posée, report proposé")
				: s("distribution annulée, report proposé");
		}

		$advanced = $eSubscriptionDistribution['advanced'];

		if($eSubscriptionDistribution['status'] === SubscriptionDistribution::ABSENT) {
			return $advanced ? s("avancé au {value}", $day) : s("reporté au {value}", $day);
		}

		// Un report sur une distribution annulée est celui du bureau (G9-19 T2), sur une distribution
		// active celui du producteur (G9-21) ou celui d'une absence. Sur une distribution active, c'est le
		// panier qui part : les autres paniers de la date restent servis. Le panier déduit garde la date qui
		// devait l'accueillir avant d'être retirée à son tour.
		$canceled = ($eSubscriptionDistribution['distribution']['status'] === Distribution::CANCELED);

		if($eSubscriptionDistribution['status'] === SubscriptionDistribution::DEDUCTED) {
			if($canceled) {
				return $advanced
					? s("distribution annulée, avancée au {value} puis déduite", $day)
					: s("distribution annulée, reportée au {value} puis déduite", $day);
			} else if($named) {
				return $advanced
					? s("avancé au {value} puis déduit", $day)
					: s("reporté au {value} puis déduit", $day);
			} else {
				return $advanced
					? s("panier avancé au {value} puis déduit", $day)
					: s("panier reporté au {value} puis déduit", $day);
			}
		}

		if($canceled) {
			return $advanced
				? s("distribution annulée, avancée au {value}", $day)
				: s("distribution annulée, reportée au {value}", $day);
		} else if($named) {
			return $advanced ? s("avancé au {value}", $day) : s("reporté au {value}", $day);
		} else {
			return $advanced
				? s("panier avancé au {value}", $day)
				: s("panier reporté au {value}", $day);
		}

	}

	/**
	 * La tête de la page du collectif fermé, avec le retour vers l'espace client pour qui est connecté.
	 * Sans connexion, ce retour mènerait à un formulaire de connexion, sans rien à y suivre.
	 */
	public function getClosedHeader(\structure\Structure $eStructure, bool $logged): string {
		return \main\DesignUi::getPageHeader(encode($eStructure['name']), back: $logged ? '/' : '');
	}

	/**
	 * La ligne d'un collectif fermé, en tête de ce qu'y suit encore l'adhérent, sur son accueil. Rien
	 * pour un collectif ouvert.
	 */
	public static function getClosedLine(\structure\Structure $eStructureAmap): string {

		if($eStructureAmap->active()) {
			return '';
		}

		return \main\DesignUi::getCallout('info', s("L'AMAP est fermée. Vos souscriptions déjà signées courent jusqu'au terme de leur contrat."));

	}

	/**
	 * La ligne du producteur sur la page d'une AMAP fermée ou qu'il a quittée : ce qui l'y retient, son
	 * dernier panier (`deliveringUntil`, `ProducerLib::fillDeliveringUntil()`) ou un règlement attendu
	 * (`unpaid`, `ProducerLib::hasUnpaid()`), après quoi elle sort de son espace la nuit suivante
	 * (`CloseLib::archiveIdleAll()`). C'est la jumelle de celle que lit l'équipe d'une AMAP fermée
	 * (`StructureAmapUi::getClosedLine()`). Rien pour un producteur actif d'une AMAP ouverte.
	 */
	public static function getProducerLine(Producer $eProducer): string {

		$left = ($eProducer['status'] === Producer::ARCHIVED);

		if(
			$left === FALSE and
			$eProducer['amap']->active()
		) {
			return '';
		}

		$lead = $left ? s("Vous ne faites plus partie de cette AMAP.") : s("L'AMAP est fermée.");

		if(
			$eProducer['deliveringUntil'] !== NULL and
			$eProducer['unpaid']
		) {
			$text = ' '.s("Vous y livrez encore jusqu'au {value}, puis elle reste dans votre espace tant qu'un règlement y est attendu.", \util\DateUi::numeric($eProducer['deliveringUntil'], \util\DateUi::DATE));
		} else if($eProducer['deliveringUntil'] !== NULL) {
			$text = ' '.s("Vous y livrez encore jusqu'au {value}, puis elle quittera votre espace.", \util\DateUi::numeric($eProducer['deliveringUntil'], \util\DateUi::DATE));
		} else if($eProducer['unpaid']) {
			$text = ' '.s("Elle reste dans votre espace tant qu'un règlement y est attendu.");
		} else if($left === FALSE) {
			$text = ' '.s("Vous n'y livrez plus rien, et elle quitte votre espace cette nuit.");
		} else {
			$text = '';
		}

		return \main\DesignUi::getCallout('info', $lead.$text);

	}

	public function getClosed(\structure\Structure $eStructureAmap): string {

		$text = s("Elle ne prend plus d'adhésion ni de souscription.");

		if($eStructureAmap['amapServing']['subscriptions'] > 0) {
			$text .= ' '.s("Les producteurs livrent les souscriptions déjà signées jusqu'au terme de leur contrat.");
		}

		if($eStructureAmap['amapServing']['orders'] > 0) {
			$text .= ' '.s("Les producteurs livrent les commandes déjà passées dans la boutique.");
		}

		return \main\DesignUi::getBlockEmpty(s("L'AMAP est fermée"), $text);

	}

	/**
	 * Le tableau de bord, qui ouvre Mon espace : ce qui demande un geste et que la signature ou la recharge règle
	 * sur place, puis la prochaine distribution du foyer à côté des dates qui la suivent (`getFollowing()`). Les
	 * tuiles viennent ensuite (`getTiles()`), une par onglet.
	 */
	public function get(\structure\Structure $eStructure, Distribution $eDistributionHome, \Collection $cVolunteerHome, \Collection $cSubscriptionRequestAccepted, \Collection $cCustomerWallet): string {

		$h = '';

		foreach($cSubscriptionRequestAccepted as $eSubscriptionRequestAccepted) {
			$h .= new SubscriptionRequestUi()->getAccepted($eSubscriptionRequestAccepted);
		}

		// Une cagnotte qui ne règle pas la prochaine distribution se range au-dessus de la distribution, et les
		// autres dans l'onglet Règlements.
		foreach($cCustomerWallet as $eCustomerWallet) {
			if($eCustomerWallet['due']) {
				$h .= new WalletUi()->getHome($eCustomerWallet, self::url($eStructure));
			}
		}

		if($eDistributionHome->notEmpty()) {

			// Les dates suivantes se posent dans un nœud à elles : enfant direct de la grille, leur carte
			// s'étirerait à la hauteur du deck et laisserait sous son contenu un fond vide.
			$h .= '<div class="util-split mb-2">';
				$h .= $this->getDistribution($eStructure, $eDistributionHome, $cVolunteerHome);
				$h .= '<div>'.$this->getFollowing($eStructure, $eDistributionHome).'</div>';
			$h .= '</div>';

		}

		return $h;

	}

	/**
	 * Les dates du foyer qui suivent celle de la carte (`cDistributionFollowing`), chacune avec ce qu'il y
	 * retire, et chacune ouvrant l'onglet Distributions à sa date. Une absence s'y lit comme sur la carte de
	 * son jour, avec son report, et une date annulée par son état. Le lieu se dit quand ce n'est pas celui de la
	 * souscription.
	 */
	public function getFollowing(\structure\Structure $eStructure, Distribution $eDistributionHome, bool $retired = FALSE): string {

		if($eDistributionHome['cDistributionFollowing']->empty()) {
			return '';
		}

		$h = '<div class="util-card">';

			$h .= '<div class="util-card-title">'.s("Les distributions suivantes").'</div>';

			$rows = '';

			foreach($eDistributionHome['cDistributionFollowing'] as $eDistribution) {

				$cells = '<div>';
					$cells .= '<b>'.ucfirst(self::getDistributionDay($eDistribution)).'</b>';
					foreach($eDistribution['cPointOther'] as $ePoint) {
						$cells .= ' · '.encode($ePoint['name']);
					}
					$cells .= '<div class="util-annotation">'.$this->getFollowingContent($eDistribution).'</div>';
				$cells .= '</div>';
				$cells .= '<span>'.\Asset::icon('chevron-right').'</span>';

				$rows .= \main\DesignUi::getRow('a', $cells, attributes: ['href' => self::urlDistribution($eStructure, $eDistribution['shopDate']['deliveryDate'], $retired)]);

			}

			$h .= \main\DesignUi::getRows($rows, 'flush');

			// La page d'un adhérent sorti les liste déjà toutes.
			if($retired === FALSE) {
				$h .= '<div class="util-mores"><a href="'.self::urlDistribution($eStructure).'" class="util-more">'.s("Toutes mes distributions").'</a></div>';
			}

		$h .= '</div>';

		return $h;

	}

	/**
	 * Ce que le foyer retire à une date suivante, un panier par souscription, ou les produits commandés pour une
	 * commande par date. Un panier reporté se nomme toujours, une absence sans report seulement quand la date
	 * en porte plusieurs.
	 */
	protected function getFollowingContent(Distribution $eDistribution): string {

		if($eDistribution['status'] === Distribution::CANCELED) {
			return '<span class="badge badge-canceled badge-dot">'.s("Annulée par l'AMAP").'</span>';
		}

		$cSubscriptionDistribution = $eDistribution['cSubscriptionDistribution'];
		$several = ($cSubscriptionDistribution->count() > 1);

		$quantity = fn(\product\Product $eProduct, float $number) => encode($eProduct['name']).(ContractProductUi::hasQuantityToName($eProduct, $number) ? ' '.ContractProductUi::getQuantity($eProduct, $number, times: TRUE) : '');

		$contents = [];

		foreach($cSubscriptionDistribution as $eSubscriptionDistribution) {

			$eSubscription = $eSubscriptionDistribution['subscription'];

			if($eSubscription['contract']['profile'] === Contract::ORDER_BY_DATE) {

				foreach($eSubscriptionDistribution['cSubscriptionDistributionProduct'] as $eSubscriptionDistributionProduct) {
					$contents[] = $quantity($eSubscriptionDistributionProduct['product'], (float)$eSubscriptionDistributionProduct['number']);
				}

				continue;

			}

			$name = $eSubscription['product']['name'];

			if($eSubscriptionDistribution['postponedTo']->notEmpty()) {
				$contents[] = encode($name).' · '.self::getDistributionAbsence($eSubscriptionDistribution, named: TRUE);
			} else if($eSubscriptionDistribution['status'] === SubscriptionDistribution::ABSENT) {

				$absence = '<span class="badge badge-text-sm-down">'.s("Absence").'</span>';

				$contents[] = $several ? encode($name).' '.$absence : $absence;

			} else {
				$contents[] = $quantity($eSubscription['product'], (float)$eSubscriptionDistribution['quantity']);
			}

		}

		return implode(', ', $contents);

	}

	/**
	 * Les tuiles du tableau de bord, une par onglet qui a quelque chose à dire, dans l'ordre des onglets. Quatre
	 * tuiles tiennent sur une rangée, les autres comptes se rangent par trois.
	 */
	public function getTiles(array $tiles): string {

		$tiles = array_filter($tiles, fn(string $tile) => $tile !== '');

		if($tiles === []) {
			return '';
		}

		return \main\DesignUi::getTiles(implode('', $tiles), [(count($tiles) === 4) ? '4' : '3']);

	}

	/**
	 * Une tuile, titrée derrière la pastille de l'AMAP et l'icône de son onglet, et dont le pied mène à l'onglet.
	 * Les tuiles de l'onglet Adhésion la reprennent : le pied y est un geste (`$moreAttributes`), ou rien.
	 * Modèle : `\structure\StructureCommunityUi::getDashboardTile()`.
	 */
	public static function getTile(string $icon, string $title, string $content, string $url = '', string $more = '', array $moreAttributes = []): string {

		$h = '<div class="util-tile">';
			$h .= '<h3 class="util-tile-title"><span class="util-icon util-icon-sm util-icon-round util-icon-amap">'.\Asset::icon($icon).'</span>'.$title.'</h3>';
			$h .= $content;
			if($more !== '') {
				$h .= '<div class="util-mores"><a href="'.$url.'" class="util-more"'.($moreAttributes === [] ? '' : ' '.attrs($moreAttributes)).'>'.$more.'</a></div>';
			}
		$h .= '</div>';

		return $h;

	}

	/**
	 * Le chiffre d'une tuile. Il ne se pose que lorsqu'il dit quelque chose à faire ou fait : `warning` pour un
	 * retard, `todo` pour un geste qui attend, `success` quand rien n'attend, précédé de sa coche, et sans ton
	 * pour une échéance à venir. L'accent se pose sur le chiffre même (`util-figure-state`).
	 */
	public static function getTileFigure(string $value, string $label, string $tone = ''): string {

		$class = match($tone) {
			'', 'success' => '',
			'warning', 'todo' => ' util-figure-state util-deck-accent-'.$tone
		};

		$h = '<div class="util-tile-figure'.$class.'">';
			$h .= '<div class="util-figure-value'.(($tone === 'success') ? ' color-success' : '').'">'.(($tone === 'success') ? \Asset::icon('check-lg').' ' : '').$value.'</div>';
			if($label !== '') {
				$h .= '<div class="util-figure-label">'.$label.'</div>';
			}
		$h .= '</div>';

		return $h;

	}

	/**
	 * Les rangs d'une tuile, un libellé et sa valeur, déjà rendus, sans valeur pour un libellé qui porte son
	 * annotation. Un rang qui mène quelque part est un lien entier, sa valeur suivie du chevron qui le dit lien.
	 */
	public static function getTileRows(array $rows): string {

		if($rows === []) {
			return '';
		}

		$list = '';

		foreach($rows as $row) {

			[$label, $value, $url] = array_pad($row, 3, NULL);

			if($url !== NULL) {
				$list .= \main\DesignUi::getRow('a', '<div>'.$label.'</div><span>'.$value.' '.\Asset::icon('chevron-right').'</span>', attributes: ['href' => $url]);
			} else {
				$list .= \main\DesignUi::getRow('div', '<div>'.$label.'</div>'.(($value === '') ? '' : '<div>'.$value.'</div>'));
			}

		}

		return \main\DesignUi::getRows($list);

	}

	/**
	 * La tuile Contrats : chaque contrat tenu avec sa formule, ou « À la commande », chaque liste d'attente, et
	 * chaque contrat à rejoindre, en lien vers sa carte de l'onglet. Seuls les contrats qui repartent, et attendent
	 * la réponse de l'adhérent, prennent un chiffre. Pas de tuile pour qui ne tient ni n'attend rien : les contrats
	 * à rejoindre sont alors en tête du tableau de bord.
	 */
	public function getTileContracts(\structure\Structure $eStructure, \Collection $cSubscriptionNamed, \Collection $cContractWaiting, \Collection $cContractOpen, int $contractsContinued): string {

		if($cSubscriptionNamed->empty() and $cContractWaiting->empty() and $contractsContinued === 0) {
			return '';
		}

		$h = ($contractsContinued > 0) ? self::getTileFigure((string)$contractsContinued, p("contrat à reconduire", "contrats à reconduire", $contractsContinued), 'todo') : '';

		$rows = [];

		foreach($cSubscriptionNamed as $eSubscription) {
			$rows[] = [
				encode($eSubscription['contract']['name']),
				match($eSubscription['contract']['profile']) {
					Contract::SEASON_BASKET => SubscriptionUi::getFormula($eSubscription),
					Contract::ORDER_BY_DATE => s("À la commande")
				}
			];
		}

		foreach($cContractWaiting as $eContractWaiting) {
			$rows[] = [encode($eContractWaiting['contract']['name']), s("en liste d'attente")];
		}

		foreach($cContractOpen as $eContract) {
			$rows[] = [encode($eContract['name']), s("à rejoindre"), SubscriptionUi::urlContracts($eStructure).'#'.SubscriptionUi::getContractsOpenId()];
		}

		$h .= self::getTileRows($rows);

		return self::getTile('file-earmark-text', self::getSpaceLabel('contract'), $h, self::urlSpace($eStructure, 'contract'), s("Voir mes contrats"));

	}

	/**
	 * La tuile Règlements, pour qui tient un contrat ou doit encore un reste sur un contrat terminé : le retard en
	 * premier, sinon la prochaine date et sa somme, puis les deux dates suivantes (`PaymentDueLib::getHome()`).
	 * « Rien à régler » ne se lit que si rien n'est dû par aucun mode : une cagnotte à recharger et une cotisation,
	 * qui disent leur montant ailleurs sur le tableau de bord, prennent sinon sa place.
	 */
	public function getTilePayments(\structure\Structure $eStructure, \Collection $cSubscriptionRunning, array $payments, \Collection $cCustomerWallet, \Collection $cMembershipDue): string {

		if($cSubscriptionRunning->empty() and $payments['state'] === 'none') {
			return '';
		}

		$rows = [];

		foreach($payments['amountsAfter'] as $date => $amount) {
			$rows[] = [\util\DateUi::numeric($date, in_array($date, $payments['datesWithYear'], TRUE) ? \util\DateUi::DATE : \util\DateUi::DAY_MONTH), \util\TextUi::money($amount)];
		}

		if($payments['state'] === 'none') {

			foreach($cCustomerWallet as $eCustomerWallet) {
				if($eCustomerWallet['due']) {
					$rows[] = [s("Cagnotte chez {value}", encode($eCustomerWallet['structure']['name'])), s("à recharger"), self::urlSpace($eStructure, 'payment')];
				}
			}

			if($cMembershipDue->notEmpty()) {
				$rows[] = [s("Cotisation"), s("à régler"), self::urlSpace($eStructure, 'membership')];
			}

		}

		$h = match($payments['state']) {
			'late' => self::getTileFigure(\util\TextUi::money($payments['amount']), s("en retard depuis le {value}", \util\DateUi::numeric($payments['date'], $payments['withYear'] ? \util\DateUi::DATE : \util\DateUi::DAY_MONTH)), 'warning'),
			'next' => self::getTileFigure(\util\TextUi::money($payments['amount']), s("à régler le {value}", \util\DateUi::numeric($payments['date'], $payments['withYear'] ? \util\DateUi::DATE : \util\DateUi::DAY_MONTH))),
			'none' => ($rows === []) ? self::getTileFigure(s("Rien à régler"), '', 'success') : ''
		};

		$h .= self::getTileRows($rows);

		return self::getTile('wallet2', self::getSpaceLabel('payment'), $h, self::urlSpace($eStructure, 'payment'), s("Voir mes règlements"));

	}

	/**
	 * La tuile Permanences, dans une AMAP qui en a : les permanences tenues sur la part que la charte demande,
	 * en vert une fois la part atteinte, chaque poste pris, puis le premier poste où l'adhérent peut encore
	 * s'inscrire tant que la part n'est pas atteinte.
	 */
	public function getTileDuties(\structure\Structure $eStructure, Configuration $eConfiguration, \Collection $cVolunteer, array $counts, ?int $dutiesRequired, Duty $eDutyOpen): string {

		if($eConfiguration->hasFeature('duties') === FALSE) {
			return '';
		}

		$h = '';

		// Un adhérent dispensé par le bureau n'a rien à faire, et le lit en vert à la place du compte.
		if($counts['exempt']) {
			$h .= self::getTileFigure(s("Dispense"), s("le bureau vous en dispense"), 'success');
		} else if($dutiesRequired !== NULL) {
			$h .= self::getTileFigure(...self::getTileDutiesFigure($counts, $dutiesRequired));
		}

		$rows = [];

		foreach($cVolunteer as $eVolunteer) {
			$eDistribution = $eVolunteer['duty']['distribution'];
			$rows[] = [\util\DateUi::numeric($eDistribution['shopDate']['deliveryDate'], $eDistribution['withYear'] ? \util\DateUi::DATE : \util\DateUi::DAY_MONTH), encode($eVolunteer['duty']['name'])];
		}

		if($eDutyOpen->notEmpty() and $counts['reached'] === FALSE) {
			$eDistribution = $eDutyOpen['distribution'];
			$rows[] = [\util\DateUi::numeric($eDistribution['shopDate']['deliveryDate'], $eDistribution['withYear'] ? \util\DateUi::DATE : \util\DateUi::DAY_MONTH), encode($eDutyOpen['name']).' <a href="'.VolunteerUi::url($eStructure).'" class="btn btn-outline-primary btn-sm">'.s("Je m'inscris").'</a>'];
		}

		$h .= self::getTileRows($rows);

		return self::getTile('person-raised-hand', self::getSpaceLabel('duty'), $h, self::urlSpace($eStructure, 'duty'), s("Voir les permanences"));

	}

	/**
	 * Le compte de la tuile Permanences, en valeur, libellé et teinte de `getTileFigure()` : les postes pris sur
	 * le total demandé tant qu'il en manque, à traiter ; le total atteint, en vert, et au-delà le nombre de postes
	 * pris seul, un compte supérieur à son total ne se lisant pas. Les permanences à venir se disent à part, comme
	 * au bureau (`VolunteerUi::getDutiesShare()`).
	 */
	public static function getTileDutiesFigure(array $counts, int $dutiesRequired): array {

		$upcoming = ($counts['upcoming'] > 0) ? ', '.p("dont {value} à venir", "dont {value} à venir", $counts['upcoming']) : '';

		if($counts['kept'] > $dutiesRequired) {
			return [(string)$counts['kept'], p("poste pris cette année", "postes pris cette année", $counts['kept']).$upcoming, 'success'];
		}

		return [s("{value} sur {required}", ['value' => $counts['kept'], 'required' => $dutiesRequired]), s("cette année").$upcoming, $counts['reached'] ? 'success' : 'todo'];

	}

	/**
	 * La tuile Adhésion. Une AMAP qui demande une cotisation dit le reste à régler, sinon l'état de l'adhésion que la
	 * liste des adhérents retient (`MembershipUi::getStatus()`) et sa période, ou « Sans adhésion » ; une adhésion
	 * expirée ou absente attend un geste, et le pied de la tuile y mène : le formulaire d'adhésion quand l'AMAP l'a
	 * ouvert, sinon un e-mail au bureau. La demande que le bureau n'a pas encore tranchée prend la place de ce geste,
	 * avec le lien qui la modifie (`MembershipRequestLib::fillAsk()`, posé par la page). Une AMAP sans cotisation ne dit
	 * rien d'une adhésion : la tuile ne garde que la charte, et en prend le nom.
	 */
	public function getTileMembership(\structure\Structure $eStructure, Configuration $eConfiguration, \Collection $cMembershipDue, Membership $eMembershipRetained, bool $charterAccepted): string {

		$membership = $eConfiguration->hasFeature('membership');
		$charter = $eConfiguration->hasCharter();

		if($membership === FALSE and $charter === FALSE) {
			return '';
		}

		$url = self::urlSpace($eStructure, 'membership');
		$rows = $charter ? self::getTileRows([$charterAccepted ? [s("Charte"), s("acceptée")] : [s("Charte"), s("à lire"), $url]]) : '';

		if($membership === FALSE) {
			return self::getTile('person-vcard', self::getSpaceLabel('membership', FALSE), $rows, $url, s("Lire la charte"));
		}

		[$value, $label, $tone] = self::getTileMembershipFigure($cMembershipDue, $eMembershipRetained);

		if($tone === 'todo') {

			if($eConfiguration['eMembershipRequestWaiting']->notEmpty()) {
				[$value, $label, $tone] = [s("Demande envoyée"), MembershipUi::getAskFigure($eConfiguration['eMembershipRequestWaiting'])[1], ''];
			}

			[$url, $more] = MembershipUi::getAsk($eStructure, $eConfiguration);

		} else {
			$more = $charter ? s("Voir mon adhésion et la charte") : s("Voir mon adhésion");
		}

		return self::getTile('person-vcard', self::getSpaceLabel('membership'), self::getTileFigure($value, $label, $tone).$rows, $url, $more);

	}

	/**
	 * Le chiffre de la tuile Adhésion d'une AMAP qui demande une cotisation, en valeur, libellé et teinte de
	 * `getTileFigure()` : le reste à régler est orangé, une adhésion expirée ou l'absence d'adhésion sont à traiter,
	 * une adhésion valide ou à venir ne demande rien.
	 */
	public static function getTileMembershipFigure(\Collection $cMembershipDue, Membership $eMembershipRetained): array {

		// Une cotisation à régler est orangée, comme dans l'onglet Adhésion et sur le badge du bureau (décidé le
		// 2026-12-08) : les autres gestes qui attendent gardent la teinte « à traiter ».
		if($cMembershipDue->notEmpty()) {
			return [\util\TextUi::money($cMembershipDue->sum('remaining')), p("cotisation à régler", "{value} cotisations à régler", $cMembershipDue->count()), 'warning'];
		}

		if($eMembershipRetained->empty()) {
			return [s("Sans adhésion"), '', 'todo'];
		}

		$period = s("du {start} au {end}", [
			'start' => \util\DateUi::numeric($eMembershipRetained['startAt'], \util\DateUi::DATE),
			'end' => \util\DateUi::numeric($eMembershipRetained['endAt'], \util\DateUi::DATE)
		]);

		return [MembershipUi::getStatus($eMembershipRetained), $period, $eMembershipRetained->isEnded() ? 'todo' : 'success'];

	}

	/**
	 * La tuile Découvrir : chaque producteur avec les contrats que l'adhérent tient chez lui et ceux qu'il peut
	 * rejoindre, puis les lieux de distribution.
	 */
	public function getTileDiscover(\structure\Structure $eStructure, \Collection $cProducer, \Collection $cPoint): string {

		$rows = [];

		foreach($cProducer as $eProducer) {

			$contracts = array_unique(array_merge(
				$eProducer['cSubscriptionRunning']->makeArray(fn(Subscription $eSubscription) => encode($eSubscription['contract']['name'])),
				$eProducer['cContractOpen']->makeArray(fn(Contract $eContract) => encode($eContract['name']))
			));

			$rows[] = [encode($eProducer['producer']['name']).(($contracts === []) ? '' : '<div class="util-annotation">'.implode(', ', $contracts).'</div>'), ''];

		}

		if($cPoint->notEmpty()) {
			$rows[] = [p("Point de retrait", "Points de retrait", $cPoint->count()).'<div class="util-annotation">'.implode(', ', $cPoint->makeArray(fn(\shop\Point $ePoint) => encode($ePoint['name']))).'</div>', ''];
		}

		if($rows === []) {
			return '';
		}

		return self::getTile('shop', self::getSpaceLabel('discover'), self::getTileRows($rows), self::urlSpace($eStructure, 'discover'), s("Découvrir l'AMAP"));

	}

	/**
	 * L'accueil de l'adhérent que le bureau a retiré (`page/home.p.php`). Son départ ne règle ni sa
	 * cotisation ni les paniers que le bureau a gardés, ou dont il a demandé l'annulation au producteur
	 * sans réponse encore : il lit à qui écrire, les distributions qui lui restent, ce qu'il doit et
	 * comment le régler, et la demande d'adhésion qu'il a envoyée pour revenir. Les onglets lui sont fermés,
	 * tout tient donc sur cette page, et aucun lien n'y mène à une fiche. Quand il ne reste rien, il ne lit que
	 * son départ et l'adresse du bureau.
	 */
	public function getRetired(
		\structure\Structure $eStructure, Distribution $eDistributionHome,
		\Collection $cSubscriptionRunning, \Collection $cSubscriptionOver, \Collection $cSubscriptionSecond,
		\Collection $cSubscriptionPayment, array $pieces, \Collection $cWalletRefund, \Collection $cCustomerWallet,
		\Collection $cMembershipDue, Configuration $eConfiguration
	): string {

		$h = '<div class="util-block-info">';
			$h .= '<h3>'.s("Vous ne faites plus partie de cette AMAP").'</h3>';
			$h .= '<p>'.s("Le bureau vous a sorti de l'AMAP.").' <a href="mailto:'.encode($eStructure['legalEmail']).'">'.s("Écrire au bureau").'</a></p>';

			if($eConfiguration['eMembershipRequestWaiting']->notEmpty()) {

				$h .= '<p>'.MembershipRequestUi::getWaiting($eConfiguration['eMembershipRequestWaiting']).'</p>';

				if($eConfiguration['membershipRequestOpen']) {
					$h .= MembershipRequestUi::getRequestLink($eStructure, $eConfiguration, 'btn btn-secondary');
				}

			}

		$h .= '</div>';

		foreach($cMembershipDue as $eMembership) {
			$h .= new MembershipUi()->getDue($eMembership, $eConfiguration);
		}

		if($eDistributionHome->notEmpty()) {

			$h .= \main\DesignUi::getTitle('h2', s("Mes distributions"));
			$h .= $this->getDistributionNeighbours($eStructure, $eDistributionHome, retired: TRUE);
			$h .= '<div class="util-split mb-2">';
				$h .= $this->getDistribution($eStructure, $eDistributionHome, new \Collection(), retired: TRUE);
				$h .= '<div>'.$this->getFollowing($eStructure, $eDistributionHome, retired: TRUE).'</div>';
			$h .= '</div>';

		}

		if(
			$cSubscriptionPayment->notEmpty() or
			$pieces !== [] or
			$cWalletRefund->notEmpty() or
			$cCustomerWallet->notEmpty() or
			$cSubscriptionSecond->notEmpty()
		) {
			$h .= SubscriptionPaymentUi::getSpace($eStructure, $cSubscriptionPayment, $pieces, $cWalletRefund, $cCustomerWallet, new \Collection(), $cSubscriptionSecond, self::url($eStructure));
		}

		if($cSubscriptionRunning->notEmpty() or $cSubscriptionOver->notEmpty()) {
			$h .= new SubscriptionUi()->getContractsRetired($eStructure, $cSubscriptionRunning, $cSubscriptionOver);
		}

		return $h;

	}

}
?>
