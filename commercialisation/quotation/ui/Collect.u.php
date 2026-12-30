<?php
namespace quotation;

class CollectUi {

	// Les prix qui bougent d'abord, puis quelques cotations qui apparaissent ou disparaissent : sans
	// écart à trier, elles tomberaient toutes sous le plafond, alors qu'un seuil changé ou les fermes
	// hors réseau ne font souvent que cela. Chaque liste a ses places réservées, et celles qu'elle ne
	// remplit pas reviennent à l'autre.
	const CHANGES_MOVED_ROWS = 10;
	const CHANGES_OTHER_ROWS = 5;

	public function __construct() {

		\Asset::css('quotation', 'quotation.css');

	}

	public static function getName(Collect $eCollect): string {

		$dates = self::getDates($eCollect);

		return ($dates['from'] === $dates['to']) ?
			s("Le {from}", $dates) :
			s("Du {from} au {to}", $dates);

	}

	public static function getLabel(Collect $eCollect): string {

		$dates = self::getDates($eCollect);

		return ($dates['from'] === $dates['to']) ?
			s("Collecte du {from}", $dates) :
			s("Collecte du {from} au {to}", $dates);

	}

	private static function getDates(Collect $eCollect): array {

		$startsAt = substr($eCollect['createdAt'], 0, 10);
		$endsAt = $eCollect->getValuationDate();

		return [
			'from' => self::getDateLabel($eCollect, $startsAt),
			'to' => self::getDateLabel($eCollect, $endsAt),
		];

	}

	/**
	 * Une date lue dans le plan de la collecte, au format que toutes y partagent : le jour et le
	 * mois quand la collecte et cette date tiennent dans la même année, la date complète sinon.
	 */
	public static function getDateLabel(Collect $eCollect, string $date): string {

		$years = [
			substr($eCollect['createdAt'], 0, 4),
			substr($eCollect->getValuationDate(), 0, 4),
			substr($date, 0, 4),
		];

		$format = (count(array_unique($years)) === 1) ? \util\DateUi::DAY_MONTH : \util\DateUi::DATE;

		return \util\DateUi::numeric($date, $format);

	}

	/**
	 * Les collectes en cours, une carte par collecte.
	 *
	 * Un réseau en tient plusieurs à la fois, et ce qui les distingue est leur périmètre : chacune
	 * porte le sien, son échéance, son décompte et ses gestes.
	 *
	 * Sans `$withButton`, l'ouverture d'une collecte ne se répète pas à côté du titre : l'onglet des
	 * collectes la porte dans la bande de l'écran, qui ne la montre que lorsque des collectes sont en
	 * cours (`quotation/view/community.v.php`). Sans collecte en cours, l'état vide garde la sienne.
	 */
	public function getOpen(\structure\Structure $eStructureCommunity, \Collection $cCollectOpen, bool $withButton = TRUE, bool $hasSector = TRUE): string {

		if($cCollectOpen->empty()) {
			return $this->getOpenEmpty($eStructureCommunity, $hasSector);
		}

		$h = \main\DesignUi::getTitle(
			'h3',
			s("Collectes en cours").' '.\main\DesignUi::getCounter($cCollectOpen->count()),
			$withButton ? '<div class="flex-buttons">'.$this->getOpenButton($eStructureCommunity, 'btn-outline-primary', $hasSector).'</div>' : ''
		);

		$h .= '<div class="util-cards util-cards-1 mb-2">';

			foreach($cCollectOpen as $eCollect) {
				$h .= $this->getOpenDeck($eStructureCommunity, $eCollect);
			}

		$h .= '</div>';

		return $h;

	}

	/**
	 * La tuile du tableau de bord du réseau. L'équipe y lit chaque collecte en cours et ses réponses,
	 * le membre seulement celles qui attendent encore quelque chose de lui (`CollectLib::fillToFill()`), avec la
	 * porte de la saisie : une collecte à laquelle il a répondu n'a plus rien à lui demander.
	 */
	public function getDashboard(\structure\Structure $eStructureCommunity, \Collection $cCollectOpen, bool $manage): string {

		if($manage === FALSE) {
			$cCollectOpen = $cCollectOpen->find(fn(Collect $eCollect) => $eCollect['toFill']);
		}

		if($cCollectOpen->empty()) {
			return '';
		}

		$h = $manage ?
			\structure\StructureCommunityUi::getDashboardFigure($cCollectOpen->count(), p("collecte en cours", "collectes en cours", $cCollectOpen->count())) :
			\structure\StructureCommunityUi::getDashboardFigure($cCollectOpen->count(), p("relevé à remplir", "relevés à remplir", $cCollectOpen->count()));

		// Le compteur reste en face de sa collecte, un nom long allant à la ligne dans sa colonne.
		$rows = '';

		foreach($cCollectOpen as $eCollect) {

			$cells = '<div>';
				$cells .= '<a href="'.self::url($eStructureCommunity, $eCollect).'">'.encode($eCollect['name']).'</a>';
				$cells .= '<div class="util-annotation">'.s("Jusqu'au {value}", \util\DateUi::numeric($eCollect['endsAt'], \util\DateUi::DAY_MONTH)).'</div>';

				if($manage === FALSE) {
					$cells .= '<div class="flex-buttons mt-1">'.$this->getInputLink($eStructureCommunity, $eCollect, 'btn-outline-primary').'</div>';
				}

			$cells .= '</div>';

			// Le nombre seul et non la phrase de la carte : la tuile se lit d'un coup d'œil, et la
			// page de la collecte détaille les réponses. Une collecte sans ferme n'a rien à compter.
			if($manage and $eCollect['answers']['total'] > 0) {
				$cells .= \main\DesignUi::getCounter($eCollect['answers']['answered']);
			}

			$rows .= \main\DesignUi::getRow('div', $cells);

		}

		$h .= \main\DesignUi::getRows($rows, attributes: ['style' => '--util-row-wrap: nowrap']);

		$h .= \structure\StructureCommunityUi::getDashboardMore(CommunityUi::url($eStructureCommunity), $manage ? s("Toutes les collectes") : s("Tous les relevés"));

		return \structure\StructureCommunityUi::getDashboardTile('quotation', s("Relevés de prix"), $h);

	}

	/**
	 * Un réseau entre deux collectes, qui est son état ordinaire dès qu'une collecte se termine.
	 */
	private function getOpenEmpty(\structure\Structure $eStructureCommunity, bool $hasSector): string {

		return \main\DesignUi::getBlockEmpty(
			s("Aucune collecte en cours"),
			$hasSector ? s("Les fermes sans compte ne saisissent leurs prix que pendant une collecte.") : self::getSectorsDisabledLink($eStructureCommunity),
			$this->getOpenButton($eStructureCommunity, 'btn-primary', $hasSector),
			attributes: ['class' => 'mb-2']
		);

	}

	public static function url(\structure\Structure $eStructureCommunity, Collect $eCollect): string {
		return CommunityUi::url($eStructureCommunity).'/collecte/'.$eCollect['id'];
	}

	public static function urlReading(\structure\Structure $eStructureCommunity, Collect $eCollect, string $reading): string {

		return self::url($eStructureCommunity, $eCollect).match($reading) {
			'collect', 'results' => '',
			'participants' => '/participants',
			'regions' => '/regions',
			'spreadsheet' => '/tableur',
		};

	}

	/**
	 * La carte d'une collecte en cours est un lien entier vers sa page : la demande, la relance et
	 * la clôture s'y font, à côté des fermes qu'elles concernent.
	 */
	private function getOpenDeck(\structure\Structure $eStructureCommunity, Collect $eCollect): string {

		$h = '<a href="'.self::url($eStructureCommunity, $eCollect).'" class="util-deck util-deck-accent-info">';

			// La pastille est dans la tête et non dans la bande d'état, dont `badge-info`
			// reprend le fond, teinté par le même accent : elle y serait invisible.
			$title = encode($eCollect['name']).' <span class="badge badge-info">'.s("Jusqu'au {value}", \util\DateUi::numeric($eCollect['endsAt'], \util\DateUi::DAY_MONTH)).'</span>';

			$h .= \main\DesignUi::getDeckHeadVisual('', $title, self::getScopeLabel($eStructureCommunity, $eCollect), 'chevron-right');

			// Un décompte sur zéro ne dit rien : une collecte sans ferme n'a pas de bande d'état, comme
			// son titre n'a pas de compteur (décidé le 14/10/2026). Elle n'a pas non plus d'e-mail à envoyer.
			if($eCollect['answers']['total'] > 0) {

				$h .= '<div class="util-deck-band util-deck-band-state">';
					$h .= self::getAnsweredLabel($eCollect['answers']);
					if($eCollect->isRequested() === FALSE) {
						$h .= ' <span class="badge badge-warning">'.s("E-mail pas encore envoyé").'</span>';
					}
				$h .= '</div>';

			}

		$h .= '</a>';

		return $h;

	}

	/**
	 * Le décompte d'une collecte en phrase, qui dit à la suite combien de réponses sont venues du
	 * seul suivi automatique (`CollectLib::getConfirmations()`).
	 */
	private static function getAnsweredLabel(array $answers): string {

		if($answers['automatic'] > 0) {
			return p("{answered} ferme sur {total} a répondu automatiquement", "{answered} fermes sur {total} ont répondu, dont {automatic} automatiquement", $answers['answered'], $answers);
		}

		return p("{answered} ferme sur {total} a répondu", "{answered} fermes sur {total} ont répondu", $answers['answered'], $answers);

	}

	/**
	 * La même mention à côté d'un décompte qui n'est qu'un nombre : dessous dans une liste
	 * (`util-helper`), à sa suite dans une fiche, qui tient chaque valeur sur sa ligne
	 * (`util-annotation`). Une collecte gelée avant que ses fermes ne soient arrêtées n'a plus de
	 * quoi la compter, et ne la porte pas.
	 */
	private static function getAutomaticHelper(?int $automatic, string $class = 'util-helper'): string {

		if($automatic === NULL or $automatic === 0) {
			return '';
		}

		return '<div class="'.$class.'">'.s("dont {value} automatiquement", $automatic).'</div>';

	}

	/**
	 * Une collecte à remplir, dont la porte mène à la page qui recueille ses prix.
	 */
	private function getOpenDeckMember(\structure\Structure $eStructureCommunity, Collect $eCollect): string {

		$title = '<a href="'.self::url($eStructureCommunity, $eCollect).'">'.encode($eCollect['name']).'</a> <span class="badge badge-info">'.s("Jusqu'au {value}", \util\DateUi::numeric($eCollect['endsAt'], \util\DateUi::DAY_MONTH)).'</span>';

		$h = '<div class="util-deck util-deck-accent-info">';
			$h .= \main\DesignUi::getDeckHeadVisual('', $title, self::getScopeMember($eCollect));
			$h .= '<div class="util-deck-band util-deck-band-doors util-deck-band-doors-1">'.$this->getInputLink($eStructureCommunity, $eCollect, 'btn-commercialisation-light').'</div>';
		$h .= '</div>';

		return $h;

	}

	private function getInputLink(\structure\Structure $eStructureCommunity, Collect $eCollect, string $btn): string {
		return '<a href="'.self::url($eStructureCommunity, $eCollect).'" class="btn btn-sm '.$btn.'">'.\Asset::icon('pencil-fill').' '.s("Saisir mes prix").'</a>';
	}

	/**
	 * Les collectes terminées, toutes déployées : l'archive d'un réseau est son historique de prix.
	 *
	 * La plus récente d'abord, l'inverse des cartes en cours, parce qu'un historique se lit du
	 * dernier au premier.
	 */
	public function getClosed(\structure\Structure $eStructureCommunity, \Collection $cCollectClosed): string {
		return $this->getRows($eStructureCommunity, $cCollectClosed, s("Collectes terminées"), TRUE);
	}

	/**
	 * Un membre lit d'une collecte ce qu'elle demande et sa réponse, que la collecte soit terminée ou non.
	 */
	private function getRows(\structure\Structure $eStructureCommunity, \Collection $cCollect, string $title, bool $manage): string {

		if($cCollect->empty()) {
			return '';
		}

		$h = \main\DesignUi::getTitle('h3', $title.' '.\main\DesignUi::getCounter($cCollect->count()), class: 'mt-2');

		$h .= '<div class="util-table util-table-even util-table-stack util-table-stack-compact util-list-cards quotation-collects'.($manage ? '' : ' quotation-collects-member').' mb-2">';

			$h .= '<div class="util-table-head hide-sm-down">';
				$h .= '<div>'.s("Collecte").'</div>';
				$h .= '<div>'.s("Périmètre").'</div>';
				$h .= '<div>'.s("Période").'</div>';
				$h .= '<div class="text-end">'.($manage ? s("Réponses") : s("Votre réponse")).'</div>';
				$h .= '<div></div>';
			$h .= '</div>';

			foreach($cCollect as $eCollect) {
				$h .= $this->getRow($eStructureCommunity, $eCollect, $manage);
			}

		$h .= '</div>';

		return $h;

	}

	/**
	 * Au téléphone, le rang s'ouvre entier sur la collecte et finit sur son chevron. La roue n'y
	 * paraît pas : ses gestes sont dans celle de la fiche (`getPageTitle()`), et une roue à côté d'un chevron
	 * prêterait à confusion. Refaire la collecte, le plus courant, se découvre aussi en glissant le rang ; la
	 * supprimer non, un geste qui détruit ne se posant pas sous le doigt. Le rang d'un membre ne glisse pas : il n'a
	 * qu'à lire la collecte.
	 */
	private function getRow(\structure\Structure $eStructureCommunity, Collect $eCollect, bool $manage): string {

		$url = self::url($eStructureCommunity, $eCollect);

		$h = '<div class="util-table-row util-table-row-open">';

			$h .= '<div class="quotation-collects-name">';
				$h .= '<a href="'.$url.'"><b>'.encode($eCollect['name']).'</b></a>';
			$h .= '</div>';

			$h .= '<div class="quotation-collects-scope'.($manage ? '' : ' util-table-stack-muted').'">'.($manage ? self::getScopeLabel($eStructureCommunity, $eCollect) : self::getScopeMember($eCollect)).'</div>';
			$h .= '<div class="quotation-collects-period util-table-stack-muted">'.($eCollect->isOpen() ? s("Jusqu'au {value}", \util\DateUi::numeric($eCollect['endsAt'], \util\DateUi::DAY_MONTH)) : self::getName($eCollect)).'</div>';

			if($manage) {
				$h .= '<div class="quotation-collects-answers text-end">'.$this->getAnswers($eCollect).'</div>';
			} else {
				$h .= '<div class="quotation-collects-answers util-table-stack-action text-end">'.$this->getUserAnswer($eCollect).'</div>';
			}

			if($manage) {
				$h .= \main\DesignUi::getListSwipe(\main\DesignUi::getListSwipeAction('arrow-repeat', s("Refaire"), 'secondary', 'href="'.self::urlAgain($eStructureCommunity, $eCollect).'"'), 'div');
			}

			// Le chevron du rang, sans jumeau : au bureau, le nom ouvre la même collecte, et le CSS ne tire
			// pas d'un lien de cellule celui qui couvre le rang (`util-table-row-open`).
			$h .= '<div class="util-table-stack-action hide-md-up"><a href="'.$url.'">'.\Asset::icon('chevron-right').'</a></div>';
			$h .= '<div class="quotation-collects-actions text-end hide-sm-down">'.($manage ? $this->getRowActions($eStructureCommunity, $eCollect) : '').'</div>';

		$h .= '</div>';

		return $h;

	}

	/**
	 * Le décompte d'une collecte terminée, pour le réseau. Une collecte qui n'attendait aucune
	 * ferme n'en a pas : « 0 sur 0 » ne dit rien (décidé le 14/10/2026). L'unité suit le seul décompte, avant ce
	 * que la dernière ligne en précise.
	 */
	private function getAnswers(Collect $eCollect): string {

		if($eCollect['answers']['total'] === 0) {
			return '';
		}

		return '<span class="util-table-unit" data-unit="'.p("réponse", "réponses", $eCollect['answers']['total']).'">'.s("{answered} sur {total}", $eCollect['answers']).'</span>'.self::getAutomaticHelper($eCollect['answers']['automatic']);

	}

	/**
	 * La réponse du lecteur à une collecte, celle de ses fermes ou celle qu'il a laissée sans ferme. Une ferme du périmètre
	 * qui a arrêté de transmettre ses prix peut encore répondre tant que la collecte est ouverte ; terminée, elle est hors
	 * collecte, comme une ferme que le périmètre écarte.
	 */
	private function getUserAnswer(Collect $eCollect): string {

		$answers = $eCollect['userAnswers'];

		if($eCollect['cStructureUser']->empty() and $eCollect['answeredByEmail']) {
			return '<span class="badge badge-success badge-text-sm-down">'.s("Répondu").'</span>';
		}

		// Une collecte ouverte qui ne demande aucun prix n'attend rien de personne (`ResponseLib::fillMissing()`)
		if($eCollect->isOpen() and $eCollect['missing'] !== NULL and $answers['answered'] === 0) {
			return '<span class="color-muted">'.s("Rien à remplir").'</span>';
		}

		if($eCollect['cStructureUser']->empty()) {
			return '';
		}

		if($answers['concerned'] === 0) {
			return '<span class="color-muted">'.(($eCollect->isOpen() and $answers['stopped'] > 0) ? s("Transmission arrêtée") : s("Hors collecte")).'</span>';
		}

		if($answers['answered'] === 0) {
			return '<span class="color-muted">'.s("Pas de réponse").'</span>';
		}

		if($answers['concerned'] === 1) {
			return '<span class="badge badge-success badge-text-sm-down">'.(($answers['automatic'] === 1) ? s("Répondu automatiquement") : s("Répondu")).'</span>';
		}

		return '<span class="badge badge-success badge-text-sm-down">'.s("{answered} sur {concerned}", $answers).'</span>'.self::getAutomaticHelper($answers['automatic']);

	}

	private static function getScopeLabel(\structure\Structure $eStructureCommunity, Collect $eCollect): string {

		return self::getTargetLabel($eStructureCommunity, $eCollect).' · '.self::getSectorLabel($eCollect, s("toutes filières"));

	}

	/**
	 * Le périmètre pour un membre, qui n'y lit que ce qui borne la collecte : « tout le réseau » ne lui apprend rien.
	 */
	private static function getScopeMember(Collect $eCollect): string {

		$targets = self::getTargets($eCollect);
		$targets[] = self::getSectorLabel($eCollect, ($targets === []) ? s("Toutes filières") : s("toutes filières"));

		return implode(' · ', $targets);

	}

	/**
	 * À qui la collecte s'adresse.
	 *
	 * Les deux listes de destinataires se croisent, et une liste vide ne filtre pas : c'est
	 * pourquoi l'absence des deux s'écrit « tout le groupe » et non « aucun sous-groupe », dans le
	 * mot du type de structure (« tout le réseau » pour un réseau). Le mode de production se dit à
	 * la suite, et seulement quand il borne la collecte.
	 */
	public static function getTargetLabel(\structure\Structure $eStructureCommunity, Collect $eCollect): string {
		return implode(' · ', self::getTargets($eCollect, \structure\StructureUi::getText($eStructureCommunity, 'sectionAll')));
	}

	/**
	 * Les destinataires un à un. `$all` nomme l'absence des deux listes, que rien ne nomme sans lui.
	 */
	private static function getTargets(Collect $eCollect, ?string $all = NULL): array {

		$parts = [];

		if($eCollect['cSection']->notEmpty()) {
			$parts[] = encode(implode(', ', $eCollect['cSection']->getColumn('name')));
		}

		if($eCollect['departments'] !== []) {
			$parts[] = p("Département {value}", "Départements {value}", count($eCollect['departments']), ['value' => implode(', ', $eCollect['departments'])]);
		}

		if($parts === [] and $all !== NULL) {
			$parts[] = $all;
		}

		if($eCollect['organic'] === Collect::YES) {
			$parts[] = ($parts === []) ? s("Fermes en agriculture biologique") : s("fermes en agriculture biologique");
		}

		return $parts;

	}

	/**
	 * Les filières que la collecte demande. `$all` est le libellé de l'absence de filtre, que
	 * l'appelant donne dans la casse de sa phrase : une marque le porte en tête, une ligne de
	 * contexte le porte à la suite du périmètre.
	 */
	public static function getSectorLabel(Collect $eCollect, string $all): string {

		return $eCollect['cSector']->empty() ?
			$all :
			encode(implode(', ', $eCollect['cSector']->getColumn('name')));

	}

	private function getRowActions(\structure\Structure $eStructureCommunity, Collect $eCollect): string {

		$items = $this->getAgainItem($eStructureCommunity, $eCollect);
		$items .= $this->getDeleteItem($eStructureCommunity, $eCollect);

		return $this->getGear($eStructureCommunity, $eCollect, $items);

	}

	/** Une nouvelle collecte qui part de celle-ci, du même mot que le glissé de son rang (`getRow()`). */
	private function getAgainItem(\structure\Structure $eStructureCommunity, Collect $eCollect): string {
		return '<a href="'.self::urlAgain($eStructureCommunity, $eCollect).'" class="dropdown-item">'.s("Refaire la collecte").'</a>';
	}

	private static function urlAgain(\structure\Structure $eStructureCommunity, Collect $eCollect): string {
		return '/quotation/community:openCollect?id='.$eStructureCommunity['id'].'&from='.$eCollect['id'];
	}

	/**
	 * Derrière un séparateur, comme toute action qui ne se défait pas, et seulement tant que la
	 * collecte se supprime (`Collect::acceptDelete()`).
	 */
	private function getDeleteItem(\structure\Structure $eStructureCommunity, Collect $eCollect): string {

		if($eCollect->acceptDelete() === FALSE) {
			return '';
		}

		$h = '<div class="dropdown-divider"></div>';
		$h .= '<a href="/quotation/community:deleteCollect?id='.$eStructureCommunity['id'].'&collect='.$eCollect['id'].'" class="dropdown-item">'.s("Supprimer la collecte").'</a>';

		return $h;

	}

	/**
	 * La roue d'une collecte, sur son rang comme sur sa page. Elle ne mène pas à la collecte, que
	 * son nom ouvre déjà sur le rang et qui est la page même où elle sert, et ne copie aucun lien :
	 * celui de la collecte se prend sur sa page, à côté des fermes qu'il invite.
	 */
	private function getGear(\structure\Structure $eStructureCommunity, Collect $eCollect, string $items): string {

		return \main\DesignUi::getGear($items, encode($eCollect['name']));

	}

	/**
	 * Le bouton reste en place, éteint, quand le réseau n'a plus de filière active : l'écran dit alors ce
	 * qui manque (`getSectorsDisabledLink()`).
	 */
	public function getOpenButton(\structure\Structure $eStructureCommunity, string $btn, bool $hasSector): string {

		if($hasSector === FALSE) {
			return '<a class="btn '.$btn.' disabled">'.s("Ouvrir une collecte").'</a>';
		}

		return '<a href="/quotation/community:openCollect?id='.$eStructureCommunity['id'].'" class="btn '.$btn.'">'.s("Ouvrir une collecte").'</a>';

	}

	public static function getSectorsDisabled(): string {
		return s("Toutes les filières sont désactivées. Réactivez-en au moins une pour ouvrir une collecte.");
	}

	public static function getSectorsDisabledLink(\structure\Structure $eStructureCommunity): string {
		return self::getSectorsDisabled().' '.self::getSectorsLink($eStructureCommunity);
	}

	private static function getSectorsLink(\structure\Structure $eStructureCommunity): string {
		return '<a href="'.CommunityUi::urlTab($eStructureCommunity, 'sectors').'">'.s("Voir les filières").'</a>';
	}

	/**
	 * Ce qui empêche la collecte de demander un prix aux fermes (`ResponseLib::fillMissing()`), la même
	 * phrase en tête de sa page et dans le refus d'un envoi.
	 */
	public static function getMissing(Collect $eCollect): string {

		return match($eCollect['missing']) {
			Collect::MISSING_SECTOR => s("Toutes les filières sont désactivées. Réactivez-en au moins une pour demander des prix aux fermes."),
			Collect::MISSING_QUOTATION => s("Aucune cotation n'est active dans cette collecte. Activez ou ajoutez une cotation pour demander des prix aux fermes."),
			Collect::MISSING_SEASON => s("Aucune cotation de cette collecte n'est de saison avant {value}. Vous ne pouvez pas demander de prix aux fermes d'ici là.", \util\DateUi::getMonthName($eCollect['missingUntil'])),
		};

	}

	/**
	 * La même chose pour un membre, à la place de la grille : il n'y peut rien, la phrase dit l'état.
	 */
	public function getMissingMember(\structure\Structure $eStructureCommunity, Collect $eCollect): string {

		return \main\DesignUi::getBlockEmpty(s("Aucun prix à renseigner"), match($eCollect['missing']) {
			Collect::MISSING_SECTOR => s("{value} ne demande de prix dans aucune filière pour l'instant.", encode($eStructureCommunity['name'])),
			Collect::MISSING_QUOTATION => s("{value} n'a choisi aucun produit pour cette collecte.", encode($eStructureCommunity['name'])),
			Collect::MISSING_SEASON => s("Les produits de cette collecte ne sont pas de saison avant {value}.", \util\DateUi::getMonthName($eCollect['missingUntil'])),
		});

	}

	private static function getMissingLink(\structure\Structure $eStructureCommunity, Collect $eCollect): string {

		$link = ($eCollect['missing'] === Collect::MISSING_SECTOR) ?
			self::getSectorsLink($eStructureCommunity) :
			'<a href="'.CommunityUi::urlTab($eStructureCommunity, 'quotations').'">'.s("Voir les cotations").'</a>';

		return self::getMissing($eCollect).' '.$link;

	}

	/**
	 * Le panneau d'ouverture, éventuellement repris d'une collecte passée.
	 *
	 * Une reprise recopie ce qui décrit la collecte et à qui elle s'adresse ; ni ses dates ni
	 * ses réponses, qui appartiennent à la campagne qu'on vient de lire.
	 */
	public function create(\structure\Structure $eStructureCommunity, \Collection $cSection, array $departments, \Collection $cSector, bool $restricted, Collect $eCollectFrom = new Collect()): \Panel {

		\Asset::js('quotation', 'collect.js');

		$eCollect = new Collect([
			'organic' => Collect::ALL,
		]);

		if($eCollectFrom->notEmpty()) {
			$eCollect['name'] = s("{name} (copie)", ['name' => $eCollectFrom['name']]);
			$eCollect['description'] = $eCollectFrom['description'];
			$eCollect['organic'] = $eCollectFrom['organic'];
		}

		$form = new \util\FormUi();

		$h = $form->openAjax('/quotation/community:doOpenCollect', ['id' => 'quotation-collect-create']);

			$h .= $form->hidden('id', $eStructureCommunity);

			$h .= '<div class="util-block-info">';
				$h .= '<p>'.s("Pendant une collecte, les fermes de votre réseau saisissent leurs prix de vente jusqu'à la date de fin que vous choisissez. Vous pouvez leur envoyer un e-mail avec leur lien de saisie, et donner le lien de la collecte à qui vous voulez : toute ferme qui l'ouvre peut saisir ses prix sans créer de compte.").'</p>';
			$h .= '</div>';

			$h .= $form->dynamicGroup($eCollect, 'name*');
			$h .= $form->dynamicGroup($eCollect, 'description');

			$h .= $this->getScope($form, $eStructureCommunity, $cSection, $departments, $restricted, $eCollectFrom);

			// Hors du groupe « Périmètre », qui n'existe pas sur un réseau sans sous-groupe ni
			// département : le mode se croise avec lui et se choisit partout.
			$h .= $form->dynamicGroup($eCollect, 'organic');

			// Une collecte sans ligne de filière les vise toutes : la reprise recoche toute la
			// liste, et non aucune case.
			$sectors = ($eCollectFrom->notEmpty() and $eCollectFrom['cSector']->notEmpty()) ? $eCollectFrom['cSector']->getIds() : $cSector->getIds();

			$h .= $form->group(
				s("Filières"),
				$form->checkboxes('sectors[]', self::getSectorValues($cSector), $sectors, ['all' => FALSE, 'columns' => 2])
			);

			$h .= $form->dynamicGroup($eCollect, 'endsAt*');

			$h .= $form->group(content: $form->submit(s("Ouvrir la collecte")));

		$h .= $form->close();

		return new \Panel(
			id: 'panel-quotation-collect-create',
			title: s("Ouvrir une collecte"),
			body: $h
		);

	}

	/**
	 * Un réseau sans sous-groupe ni département n'a rien à restreindre : le choix disparaît
	 * avec ce qu'il aurait ouvert, et la collecte vise tout le réseau.
	 *
	 * Un réseau dont le périmètre d'intervention est vide lit à la place des départements
	 * qu'il n'en a indiqué aucun, et où les indiquer.
	 */
	private function getScope(\util\FormUi $form, \structure\Structure $eStructureCommunity, \Collection $cSection, array $departments, bool $restricted, Collect $eCollectFrom): string {

		$sections = $eCollectFrom->empty() ? [] : $eCollectFrom['cSection']->getIds();

		$perimeterMissing = ($departments === []);

		$h = '';

		if($cSection->notEmpty() or $departments !== []) {

			$h .= $form->group(
				s("Périmètre"),
				$form->radios('scope', [
					CollectLib::SCOPE_ALL => \structure\StructureUi::getText($eStructureCommunity, 'sectionAll'),
					CollectLib::SCOPE_RESTRICTED => s("Restreindre le périmètre"),
				], $restricted ? CollectLib::SCOPE_RESTRICTED : CollectLib::SCOPE_ALL, ['required' => TRUE])
			);

			$h .= '<div id="quotation-collect-scope"'.($restricted ? '' : ' class="hide"').'>';

				if($cSection->notEmpty()) {

					$h .= $form->group(
						s("Sous-groupes"),
						$form->checkboxes('sections[]', self::getSectionValues($cSection), $sections, ['all' => FALSE, 'columns' => 2])
					);

				}

				if($departments !== []) {

					$values = self::getDepartmentValues($departments);

					// Les cases cochées se retrouvent par les clés du tableau des valeurs, jamais
					// par les codes eux-mêmes : PHP fait d'une clé « 24 » un entier et laisse « 03 »
					// en chaîne, quand `checkboxes()` compare au type près.
					$selected = $eCollectFrom->empty() ?
						NULL :
						array_keys(array_intersect_key($values, array_flip($eCollectFrom['departments'])));

					$h .= $form->group(
						s("Départements"),
						$form->checkboxes('departments[]', $values, $selected, ['all' => FALSE, 'columns' => 2])
					);

				} else if($perimeterMissing) {
					$h .= $this->getPerimeterMissing($form, $eStructureCommunity);
				}

			$h .= '</div>';

		} else if($perimeterMissing) {
			$h .= $this->getPerimeterMissing($form, $eStructureCommunity);
		}

		return $h;

	}

	/**
	 * Le lien vise l'onglet par `&tab=` et le champ par son ancre, comme la carte de l'outil des
	 * aides (`aid\AidUi::getPerimeterMissing()`) : l'ancre seule tomberait dans un panneau fermé.
	 */
	private function getPerimeterMissing(\util\FormUi $form, \structure\Structure $eStructureCommunity): string {

		return $form->group(
			s("Départements"),
			'<p class="util-empty mb-0">'.s("Votre réseau n'a indiqué aucun département dans son <link>périmètre d'intervention</link>.", [
				'link' => '<a href="'.\structure\StructureUi::urlStructureGeneral($eStructureCommunity).'&tab=structure-administrative#community-departments" target="_blank">',
			]).'</p>'
		);

	}

	/**
	 * Ce qu'une collecte ouverte laisse corriger : ce que les fermes lisent, et rien de ce qui
	 * décide de son décompte.
	 */
	public function update(\structure\Structure $eStructureCommunity, Collect $eCollect): \Panel {

		$form = new \util\FormUi();

		$h = $form->openAjax('/quotation/community:doUpdateCollect');

			$h .= $form->hidden('id', $eStructureCommunity);
			$h .= $form->hidden('collect', $eCollect);

			$h .= $form->dynamicGroup($eCollect, 'name*');
			$h .= $form->dynamicGroup($eCollect, 'description');

			$h .= $form->group(content: $form->submit(s("Enregistrer")));

		$h .= $form->close();

		return new \Panel(
			id: 'panel-quotation-collect-update',
			title: s("Modifier la collecte"),
			body: $h
		);

	}

	private static function getSectionValues(\Collection $cSection): array {

		$values = [];

		foreach($cSection as $eSection) {
			$values[$eSection['id']] = encode($eSection['name']);
		}

		return $values;

	}

	/**
	 * Le code devant le nom : la liste est rangée par code, et un lecteur qui cherche le sien
	 * le connaît par son numéro.
	 */
	private static function getDepartmentValues(array $departments): array {

		$names = \main\FranceUi::getDepartmentNames();

		$values = [];

		foreach($departments as $department) {
			$values[$department] = encode($department.(isset($names[$department]) ? ' '.$names[$department] : ''));
		}

		return $values;

	}

	private static function getSectorValues(\Collection $cSector): array {

		$values = [];

		foreach($cSector as $eSector) {
			$values[$eSector['id']] = encode($eSector['name']);
		}

		return $values;

	}

	/**
	 * La collecte et ses fermes. En cours, c'est tout l'écran, et la date des prix le ferme ;
	 * terminée, c'est l'onglet Collecte, les prix ayant le leur (`getResults()`).
	 *
	 * Ce qui décrit la collecte voyage sur elle, comme `remindable` que la page y pose déjà : la
	 * composition ne reçoit alors que les objets dont elle ne peut pas disposer
	 * autrement.
	 *
	 * Le titre, ses gestes et ses onglets sont dans la bande de l'écran (`getPageTitle()`,
	 * `getReadingTabs()`) ; ce que la collecte est ouvre le contenu (`getFacts()`).
	 */
	public function getPage(\structure\Structure $eStructureCommunity, \structure\Community $eCommunity, Collect $eCollect): string {

		$h = $this->getFactsRecord($eCollect, TRUE, $eCollect->isOpen() ? $this->getRequestedItem($eCollect).$this->getAddressItem($eCommunity, $eCollect) : '');
		$h .= new CommunityUi()->getRespondents($eStructureCommunity, $eCollect);

		if($eCollect->isOpen()) {
			$h .= $this->getPricesTitle().$this->getPricesLater($eCollect);
		}

		return $h;

	}

	/**
	 * Les Résultats d'une collecte terminée : ses prix, avec sous leur titre les fermes et les réglages qui les ont
	 * calculés, puis le mot qui part avec eux.
	 */
	public function getResults(\structure\Structure $eStructureCommunity, \structure\Community $eCommunity, Collect $eCollect): string {

		return $this->getPrices($eStructureCommunity, $eCommunity, $eCollect, $this->getPricesReading($eStructureCommunity, $eCollect)).
			$this->getWord($eStructureCommunity, $eCollect);

	}

	/**
	 * Les onglets de lecture d'une collecte terminée, en `.tab-item` pour la bande de l'écran. Une
	 * collecte en cours n'a pas encore de prix, ni donc de Résultats ni de Régions : elle n'a qu'un
	 * écran.
	 */
	public function getReadingTabs(\structure\Structure $eStructureCommunity, Collect $eCollect, string $selected, bool $regions): string {

		if($eCollect->acceptPrices() === FALSE) {
			return '';
		}

		$readings = [
			'participants' => s("Collecte"),
			'results' => s("Résultats"),
		];

		if($regions) {
			$readings['regions'] = s("Régions");
		}

		$h = '';

		foreach($readings as $reading => $label) {
			$h .= '<a href="'.self::urlReading($eStructureCommunity, $eCollect, $reading).'" class="tab-item'.($reading === $selected ? ' selected' : '').'">'.$label.'</a>';
		}

		return $h;

	}

	/**
	 * La tête de la page d'une collecte : le nom porte le retour, la marque porte l'état. Le décompte
	 * des réponses ouvre le contenu, avec ce que la collecte est (`getFacts()`).
	 */
	public function getPageTitle(\structure\Structure $eStructureCommunity, Collect $eCollect): string {

		[$create, $tools, $items] = $this->getPageDoors($eStructureCommunity, $eCollect);

		$items .= $eCollect->isOpen() ?
			'<a href="/quotation/community:updateCollect?id='.$eStructureCommunity['id'].'&collect='.$eCollect['id'].'" class="dropdown-item">'.s("Modifier le nom et la description").'</a>' :
			$this->getAgainItem($eStructureCommunity, $eCollect);

		$items .= $this->getDeleteItem($eStructureCommunity, $eCollect);

		return $this->getPageHead(
			$eStructureCommunity,
			$eCollect,
			state: $this->getPageState($eCollect, TRUE),
			tools: $tools,
			create: $create,
			settings: $this->getGear($eStructureCommunity, $eCollect, $items),
			context: ($eCollect->isOpen() and $eCollect->acceptAsk() === FALSE) ? self::getMissingLink($eStructureCommunity, $eCollect) : ''
		);

	}

	/**
	 * `$eStructureProducer` est la ferme qui répond à une collecte ouverte, sa réponse prenant la place de l'échéance.
	 */
	public function getPageMemberTitle(\structure\Structure $eStructureCommunity, Collect $eCollect, \structure\Structure $eStructureProducer = new \structure\Structure()): string {

		$answeredAt = $eStructureProducer->empty() ? NULL : $eStructureProducer['answeredAt'];

		return $this->getPageHead($eStructureCommunity, $eCollect, $this->getAnswerState($eCollect, $answeredAt));

	}

	/**
	 * La marque d'état de la collecte pour qui y répond : la date de sa réponse, sinon la période de la collecte.
	 */
	public function getAnswerState(Collect $eCollect, ?string $answeredAt): string {

		if($answeredAt !== NULL) {
			return '<span class="badge badge-success">'.s("Vous avez répondu le {value}", \util\DateUi::numeric($answeredAt, \util\DateUi::DAY_MONTH)).'</span>';
		}

		return $this->getPageState($eCollect, FALSE);

	}

	/**
	 * L'envoi du relevé remplace la fin de la collecte dans la marque d'état, pour qui l'envoie :
	 * c'est le dernier état d'une collecte, et le premier message parti fige déjà ses réglages.
	 */
	private function getPageState(Collect $eCollect, bool $manage): string {

		if($eCollect->isOpen()) {
			return '<span class="badge badge-info">'.s("En cours jusqu'au {value}", \util\DateUi::numeric($eCollect['endsAt'], \util\DateUi::DAY_MONTH)).'</span>';
		}

		if($manage and $eCollect->isReportStarted()) {
			return '<span class="badge badge-success">'.s("Relevé envoyé le {value}", \util\DateUi::numeric($eCollect['report']['sentAt'], \util\DateUi::DAY_MONTH)).'</span>';
		}

		return '<span class="badge badge-success">'.s("Terminée le {value}", \util\DateUi::numeric($eCollect->getValuationDate(), \util\DateUi::DAY_MONTH)).'</span>';

	}

	private function getPageHead(\structure\Structure $eStructureCommunity, Collect $eCollect, string $state, string $tools = '', string $create = '', string $settings = '', string $context = ''): string {

		return \main\DesignUi::getPageHeader(
			encode($eCollect['name']),
			context: $context,
			state: $state,
			back: CommunityUi::url($eStructureCommunity),
			tools: $tools,
			create: $create,
			settings: $settings,
			backLabel: s("Relevés de prix")
		);

	}

	/**
	 * Ce que la collecte est, en premiers rangs de la fiche qui ouvre son contenu : sa période, son
	 * périmètre et ses filières quand le réseau les a restreints, et pour lui (`$manage`) ses réponses.
	 *
	 * Le décompte vient de `counts` tant que la collecte est ouverte et de `answers` une fois
	 * qu'elle est terminée : les réponses d'une collecte close sont figées, les relire les ferait
	 * varier avec les rattachements qui changent après coup. Une collecte qui n'attendait aucune
	 * ferme n'a pas de décompte, « 0 sur 0 » ne disant rien.
	 */
	private function getFacts(Collect $eCollect, bool $manage): string {

		$h = \main\DesignUi::getRecordItem(s("Période"), self::getName($eCollect));

		$targets = self::getTargets($eCollect);

		if($targets !== []) {
			$h .= \main\DesignUi::getRecordItem(s("Périmètre"), implode(' · ', $targets));
		}

		if($eCollect['cSector']->notEmpty()) {
			$h .= \main\DesignUi::getRecordItem(s("Filières"), self::getSectorLabel($eCollect, ''));
		}

		if($manage) {

			$answers = $eCollect->isOpen() ? $eCollect['counts'] : $eCollect['answers'];

			if($answers['total'] > 0) {
				$h .= \main\DesignUi::getRecordItem(s("Réponses"), p("{answered} ferme sur {total}", "{answered} fermes sur {total}", $answers['answered'], $answers).self::getAutomaticHelper($answers['automatic'], 'util-annotation'));
			}

		}

		return $h;

	}

	/**
	 * La fiche de ce que la collecte est, en tête de ses écrans : la collecte ouverte, l'onglet Collecte
	 * d'une collecte terminée, ses Régions et la page d'un membre. `$items` ferme la liste sur les
	 * rangées propres à un écran, comme l'adresse d'une collecte ouverte (`getAddressItem()`).
	 */
	public function getFactsRecord(Collect $eCollect, bool $manage, string $items = ''): string {

		return \main\DesignUi::getRecord('<ul class="util-record-list">'.$this->getFacts($eCollect, $manage).$items.'</ul>', class: 'mb-2');

	}

	/** Si les fermes ont reçu l'e-mail d'une collecte ouverte, et quand : sans lui, elles ne savent pas qu'elle l'est. */
	private function getRequestedItem(Collect $eCollect): string {

		return \main\DesignUi::getRecordItem(s("E-mail aux fermes"), $eCollect->isRequested() ?
			s("Envoyé le {value}", \util\DateUi::numeric($eCollect['requestedAt'], \util\DateUi::DAY_MONTH)) :
			'<b class="color-warning">'.s("Pas encore envoyé").'</b>');

	}

	/**
	 * L'adresse publique de la collecte, que le réseau diffuse aux fermes, en lien vers elle-même dans
	 * le même onglet comme celle de la boutique et du site, suivie du bouton qui la copie. `doCopy()`
	 * copie le texte de l'élément que `data-copy-selector` désigne : c'est l'adresse affichée, et non une
	 * copie cachée à côté.
	 *
	 * Le bouton n'a pas de message, et son libellé est le nom caché de l'icône, que lit un lecteur
	 * d'écran : `doCopy()` y change le presse-papiers en coche, à la même largeur, et un message vide
	 * n'ouvre pas de pastille. La coche, à côté de l'adresse, dit que c'est copié.
	 */
	private function getAddressItem(\structure\Community $eCommunity, Collect $eCollect): string {

		$id = 'quotation-collect-address-'.$eCollect['id'];

		$url = encode(ResponseUi::urlCollect($eCommunity, $eCollect));

		$value = '<a href="'.$url.'" id="'.$id.'">'.$url.'</a>';
		$value .= \util\TextUi::copy('#'.$id, '', '<span class="util-icon-name">'.s("Copier l'adresse de la collecte").'</span>', 'btn btn-only-icon btn-outline-primary');

		return \main\DesignUi::getRecordItem(s("Adresse"), $value);

	}

	/**
	 * La page d'une collecte terminée pour un membre du réseau : ses prix, la place de sa ferme parmi eux, et les prix que
	 * ses fermes y avaient. En cours, la page recueille leurs prix (`AnswerUi`). Son titre est dans la bande de l'écran
	 * (`getPageMemberTitle()`).
	 */
	public function getPageMember(\structure\Structure $eStructureCommunity, Collect $eCollect, bool $contributor, int $minimum): string {

		$h = $this->getFactsRecord($eCollect, FALSE);
		$h .= $this->getPricesMember($eStructureCommunity, $eCollect, $contributor, $minimum);

		foreach($eCollect['cStructurePriced'] as $eStructureProducer) {
			$h .= $this->getPricesOwn($eStructureProducer);
		}

		return $h;

	}

	/**
	 * Les prix d'une ferme à la date d'une collecte terminée (`ResultLib::getPricedByCollect()`), sans champ : la collecte ne
	 * prend plus de correction.
	 */
	private function getPricesOwn(\structure\Structure $eStructureProducer): string {

		$cQuotation = $eStructureProducer['cQuotationOwn'];

		$h = \main\DesignUi::getTitle('h3', s("Vos prix · {value}", encode($eStructureProducer['name'])).' '.\main\DesignUi::getCounter($cQuotation->count()), class: 'mt-2');

		$h .= '<div class="util-table util-table-bordered quotation-contribute-read mb-2">';

			$h .= '<div class="util-table-head">';
				$h .= '<div>'.s("Produit").'</div>';
				$h .= '<div class="text-end">'.s("Vente directe").'<small class="quotation-head-taxes">'.s("TTC").'</small></div>';
				$h .= '<div class="text-end">'.s("Vente en magasin").'<small class="quotation-head-taxes">'.s("HT").'</small></div>';
			$h .= '</div>';

			foreach($cQuotation as $eQuotation) {

				$subject = '<span class="util-list-subject">'.encode($eQuotation['name']).' <small class="quotation-entry-unit">'.s("par {unit}", ['unit' => encode($eQuotation['unit']['singular'])]).'</small></span>';

				$h .= '<div class="util-table-row">';
					$h .= '<div>'.TableUi::getVignette($eQuotation, $subject, 'span').'</div>';

					foreach(['ownPrivate', 'ownPro'] as $property) {
						$h .= '<div class="text-end">'.(($eQuotation[$property] === NULL) ? \util\TextUi::none() : \util\TextUi::money($eQuotation[$property])).'</div>';
					}

				$h .= '</div>';

			}

		$h .= '</div>';

		return $h;

	}

	/**
	 * Les prix d'une collecte terminée, un circuit à la fois : la position et l'écart de la ferme
	 * prennent deux colonnes, que le tableau des deux circuits côte à côte n'a pas.
	 */
	private function getPricesMember(\structure\Structure $eStructureCommunity, Collect $eCollect, bool $contributor, int $minimum): string {

		$cQuotation = $eCollect['cQuotationPublished'];
		$types = $eCollect['circuits'];

		$h = \main\DesignUi::getTitle(
			NULL,
			'<div>'.
				($cQuotation->empty() ?
					'<h3>'.s("Prix").'</h3>' :
					'<h3'.$this->getPricesTitleTaxes($eCollect['type']).'>'.s("Prix").' '.\main\DesignUi::getCounter($cQuotation->count()).'</h3>').
				(($eCollect['eStructureOwn']->notEmpty() and $eCollect['cStructureUser']->count() > 1) ? '<div class="color-muted">'.s("Position et écart de la ferme {value}", encode($eCollect['eStructureOwn']['name'])).'</div>' : '').
			'</div>',
			count($types) > 1 ? '<div>'.$this->getPriceChip($eStructureCommunity, $eCollect, $types, (string)$eStructureCommunity['id']).'</div>' : '',
			'mt-2'
		);

		if($cQuotation->notEmpty()) {

			$h .= $this->getPriceTable($cQuotation, $eCollect['type'], own: TRUE, contributor: $contributor);

			if($contributor === FALSE and $eCollect['eStructureInput']->notEmpty()) {
				$h .= $this->getPricesReciprocity($eCollect['eStructureInput']);
			}

			return $h;

		}

		return $h.$this->getPricesEmpty($eStructureCommunity, $eCollect, $minimum);

	}

	/**
	 * Le geste qui reste à faire à qui n'alimente pas les relevés de prix.
	 *
	 * Le bandeau dit ce qui manque, pas ce qui est interdit : la médiane reste visible,
	 * c'est la fourchette et le positionnement qui se gagnent en participant.
	 */
	private function getPricesReciprocity(\structure\Structure $eStructure): string {

		$h = '<div class="util-block-todo">';
			$h .= '<div class="util-block-info-text">';
				$h .= '<div class="util-block-info-title">'.s("Vous n'alimentez pas les relevés de prix").'</div>';
				$h .= '<div class="util-block-info-help">'.s("La fourchette, votre position et votre écart sont réservés aux producteurs qui transmettent leurs prix.").'</div>';
			$h .= '</div>';
			$h .= '<div class="util-block-info-actions">';
				$h .= '<a href="'.QuotationUi::url($eStructure).'" class="btn">'.s("Transmettre mes prix").'</a>';
			$h .= '</div>';
		$h .= '</div>';

		return $h;

	}

	/**
	 * Les collectes du réseau pour un membre : celles qui attendent quelque chose de lui (`CollectLib::fillToFill()`), puis
	 * toutes les autres, en cours ou terminées, avec sa réponse.
	 */
	public function getListMember(\structure\Structure $eStructureCommunity, \Collection $cCollectOpen, \Collection $cCollectClosed): string {

		if($cCollectOpen->empty() and $cCollectClosed->empty()) {
			return $this->getEmptyMember();
		}

		$cCollectToFill = $cCollectOpen->find(fn(Collect $eCollect) => $eCollect['toFill']);

		$cCollectOther = $cCollectOpen
			->find(fn(Collect $eCollect) => $eCollect['toFill'] === FALSE)
			->mergeCollection($cCollectClosed, reindex: FALSE);

		if($cCollectToFill->empty()) {
			return $this->getRows($eStructureCommunity, $cCollectOther, s("Collectes"), FALSE);
		}

		$h = \main\DesignUi::getTitle('h3', s("Collectes à remplir").' '.\main\DesignUi::getCounter($cCollectToFill->count()));

		$h .= '<div class="util-cards util-cards-1 mb-2">';

			foreach($cCollectToFill as $eCollect) {
				$h .= $this->getOpenDeckMember($eStructureCommunity, $eCollect);
			}

		$h .= '</div>';

		return $h.$this->getRows($eStructureCommunity, $cCollectOther, s("Autres collectes"), FALSE);

	}

	private function getEmptyMember(): string {
		return \main\DesignUi::getBlockEmpty(s("Aucune collecte de prix pour l'instant"));
	}

	/**
	 * Les gestes de la page, dans l'ordre de ce qu'elle attend.
	 *
	 * Le bouton plein est le geste qui fait avancer la collecte, et il n'y en a pas quand rien ne presse (décidé le
	 * 2026-12-24) : demander leurs prix aux fermes tant qu'aucun e-mail n'est parti, relancer celles qu'un e-mail peut
	 * encore toucher, terminer quand toutes ont répondu. Terminer reste toujours possible, en bouton de contour au bureau et
	 * dans la roue au téléphone, où il garde son nom. Une collecte terminée n'a plus qu'un geste plein, envoyer son
	 * relevé, que la clôture ne porte pas (décidé le 2026-10-02, « Elle ferme la saisie, l'envoi est
	 * à part »). Ses réglages et le mot qui l'accompagne se modifient depuis leur fiche, au-dessus
	 * des prix.
	 *
	 * Les gestes de la collecte ouverte ouvrent un panneau, aucun le `confirm()` du navigateur :
	 * chacun écrit aux fermes ou leur ferme la saisie, et le `confirm()` ne sait dire ni ce qui
	 * part, ni à combien, ni ce qui reste possible après.
	 *
	 * La demande et la relance restent en place, éteintes, quand la collecte n'a aucun prix à demander :
	 * la tête de la page dit pourquoi (`getMissing()`).
	 *
	 * Rendus pour la tête de la page : le geste plein à son bout (`create`), les autres dans la
	 * barre (`tools`), et ce que la roue en reprend au téléphone, en `[$create, $tools, $items]`.
	 */
	public function getPageDoors(\structure\Structure $eStructureCommunity, Collect $eCollect): array {

		if($eCollect->acceptClose() === FALSE) {

			// Un envoi interrompu se reprend vers les adresses qui n'ont rien reçu.
			$create = ($eCollect->acceptReport() and $eCollect->acceptSendReport() and $eCollect['report']['remaining'] > 0) ?
				\main\DesignUi::getActionButton(s("Envoyer le relevé aux fermes"), 'send', ['href' => '/quotation/community:sendReport?id='.$eStructureCommunity['id'].'&collect='.$eCollect['id']]) :
				'';

			return [$create, '', ''];

		}

		$urlClose = '/quotation/community:closeCollect?id='.$eStructureCommunity['id'].'&collect='.$eCollect['id'];
		$getAsk = fn(string $label, string $icon, string $url): string => \main\DesignUi::getActionButton($label, $icon, $eCollect->acceptAsk() ? ['href' => $url] : ['class' => 'disabled']);

		// Une demande sans destinataire ne part pas : l'action qui fait avancer la collecte est alors « Inviter des fermes ».
		if($eCollect->acceptRequest() and $eCollect['counts']['requests'] > 0) {
			$create = $getAsk(s("Envoyer un e-mail aux fermes"), 'send', self::urlRequest($eStructureCommunity, $eCollect));
		} else if($eCollect->acceptRemind() and $eCollect['remindable'] > 0) {
			$create = $getAsk(self::getRemindLabel($eCollect['remindable']), 'arrow-repeat', self::urlRemind($eStructureCommunity, $eCollect));
		} else if($eCollect['counts']['answered'] > 0 and $eCollect['counts']['pending'] === 0) {
			return [\main\DesignUi::getActionButton(s("Terminer la collecte"), 'check-lg', ['href' => $urlClose]), '', ''];
		} else {
			$create = '';
		}

		return [
			$create,
			'<a href="'.$urlClose.'" class="btn btn-outline-secondary hide-sm-down">'.\main\DesignUi::getGestureLabel('check-lg', s("Terminer la collecte")).'</a>',
			'<a href="'.$urlClose.'" class="dropdown-item hide-md-up">'.s("Terminer la collecte").'</a>'
		];

	}

	private static function getWeighButtons(string $action): string {

		$h = '<div class="flex-buttons">';
			$h .= $action;
			$h .= '<a onclick="Lime.Panel.closeLast()" class="btn btn-outline-primary">'.s("Annuler").'</a>';
		$h .= '</div>';

		return $h;

	}

	/**
	 * Les quatre gestes d'une collecte qui atteignent les fermes pèsent ce qu'ils font avant de le
	 * faire (`DesignUi::getWeigh()`, décidé le 13/10/2026) : ce qui part et à combien, ce qui ne
	 * change pas. Le bloc informe, le panneau agit : ses boutons suivent le bloc dans le corps, comme
	 * ceux de `DesignUi::getConfirmPanel()`, le pied restant aux panneaux longs.
	 */
	public function requestCollect(\structure\Structure $eStructureCommunity, Collect $eCollect, int $targets, \mail\Customize $eCustomize): \Panel {

		return new \Panel(
			id: 'panel-quotation-collect-request',
			title: s("Envoyer un e-mail aux fermes ?"),
			subTitle: encode($eCollect['name']),
			body: \main\DesignUi::getWeigh(
				'info',
				'send',
				NULL,
				NULL,
				[
					['icon' => 'envelope', 'text' => p("<b>Une ferme</b> recevra un e-mail pour lui demander ses prix, avec son lien de saisie.", "<b>{value} fermes</b> recevront un e-mail pour leur demander leurs prix, avec leur lien de saisie.", $targets)],
					['icon' => 'calendar-check', 'text' => s("<b>Le lien de saisie</b> restera ouvert jusqu'au {value}.", \util\DateUi::numeric($eCollect['endsAt'], \util\DateUi::DATE))],
				],
				[
					s("Vous relancez ensuite les fermes qui ne répondent pas."),
					s("Vous terminez la collecte quand vous voulez."),
				],
				NULL
			).self::getWeighButtons('<a data-ajax="/quotation/community:doRequestCollect" post-id="'.$eStructureCommunity['id'].'" post-collect="'.$eCollect['id'].'" class="btn btn-primary">'.s("Envoyer la demande").'</a>').
			new MailUi()->getCollectMail(CommunityMail::CUSTOMIZE_REQUEST, $eCollect, $eCustomize, s("L'e-mail envoyé"))
		);

	}

	/**
	 * La fin d'une collecte se pèse sur ce qu'elle donnera. `$covered` est le nombre de fermes du produit le mieux couvert
	 * (`ReferenceLib::countBestCovered()`) : sous le seuil du réseau, `$minimum`, aucun prix ne sera publié, et le panneau
	 * propose d'abord l'e-mail qui peut encore partir, comme la tête de la page (`getPageDoors()`), la demande si les
	 * fermes ne l'ont pas reçue, sinon la relance de `$remindable` fermes.
	 */
	public function closeCollect(\structure\Structure $eStructureCommunity, Collect $eCollect, array $answers, int $covered, int $minimum, int $remindable): \Panel {

		$isShort = ($covered < $minimum);
		$consequences = [];

		if($isShort) {
			$consequences[] = [
				'icon' => 'exclamation-triangle',
				'alert' => TRUE,
				'text' => ($covered === 0) ?
					s("<b>Aucun prix</b> ne pourra être publié. Il faut les prix de {minimum} fermes sur un même produit, et aucune ferme n'a de prix dans cette collecte.", ['minimum' => $minimum]) :
					s("<b>Aucun prix</b> ne pourra être publié. Il faut les prix de {minimum} fermes sur un même produit, et aucun produit n'en a plus de {value}.", ['minimum' => $minimum, 'value' => $covered])
			];
		}

		$consequences[] = [
			'icon' => 'lock',
			'text' => ($answers['pending'] > 0) ?
				p("<b>La ferme sans réponse</b> ne pourra plus envoyer de prix.", "<b>Les {value} fermes sans réponse</b> ne pourront plus envoyer de prix.", $answers['pending']) :
				s("<b>Les fermes</b> ne pourront plus corriger leurs prix.")
		];

		if($isShort === FALSE) {

			$priced = $answers['answered'] + $answers['reused'];

			$consequences[] = [
				'icon' => 'list-check',
				'text' => ($answers['reused'] > 0) ?
					p("<b>Le relevé</b> sera calculé avec une ferme, par des prix donnés avant la collecte.", "<b>Le relevé</b> sera calculé avec {value} fermes, dont {reused} par des prix donnés avant la collecte.", $priced, ['reused' => $answers['reused']]) :
					p("<b>Le relevé</b> sera calculé avec une ferme.", "<b>Le relevé</b> sera calculé avec {value} fermes.", $priced)
			];

		}

		$close = fn(string $label, string $class): string => '<a data-ajax="/quotation/community:doCloseCollect" post-id="'.$eStructureCommunity['id'].'" post-collect="'.$eCollect['id'].'" class="btn '.$class.'">'.$label.'</a>';

		$mail = '';

		if($isShort and $eCollect->acceptAsk()) {

			if($eCollect->acceptRequest() and $answers['requests'] > 0) {
				$mail = '<a href="'.self::urlRequest($eStructureCommunity, $eCollect).'" class="btn btn-primary">'.s("Envoyer un e-mail aux fermes").'</a>';
			} else if($remindable > 0) {
				$mail = '<a href="'.self::urlRemind($eStructureCommunity, $eCollect).'" class="btn btn-primary">'.self::getRemindLabel($remindable).'</a>';
			}

		}

		$actions = $mail.$close($isShort ? s("Terminer sans prix") : s("Terminer"), ($mail === '') ? 'btn-primary' : 'btn-outline-primary');

		return new \Panel(
			id: 'panel-quotation-collect-close',
			title: s("Terminer la collecte ?"),
			subTitle: encode($eCollect['name']),
			body: \main\DesignUi::getWeigh(
				$isShort ? 'warning' : 'info',
				'check-lg',
				NULL,
				NULL,
				$consequences,
				$isShort ? [s("Aucun e-mail ne part.")] : [s("Aucun e-mail ne part."), s("Vous réglez le relevé avant de l'envoyer aux fermes.")],
				FALSE
			).self::getWeighButtons($actions)
		);

	}

	private static function urlRequest(\structure\Structure $eStructureCommunity, Collect $eCollect): string {
		return '/quotation/community:requestCollect?id='.$eStructureCommunity['id'].'&collect='.$eCollect['id'];
	}

	private static function urlRemind(\structure\Structure $eStructureCommunity, Collect $eCollect): string {
		return '/quotation/community:remindCollect?id='.$eStructureCommunity['id'].'&collect='.$eCollect['id'];
	}

	private static function getRemindLabel(int $remindable): string {
		return p("Relancer une ferme", "Relancer {value} fermes", $remindable);
	}

	/**
	 * La suppression se pèse sans décompte : les réponses des fermes ne partent pas avec la
	 * collecte, seul ce qui n'existe que pour elle disparait.
	 */
	public function deleteCollect(\structure\Structure $eStructureCommunity, Collect $eCollect): \Panel {

		$consequences = [
			['icon' => 'x-lg', 'text' => s("<b>La collecte</b> disparaitra des relevés de prix du réseau.")],
			['icon' => 'link-45deg', 'text' => s("<b>Son lien</b> n'ouvrira plus rien, y compris dans les e-mails déjà envoyés aux fermes.")],
		];

		if($eCollect->isFrozen()) {
			$consequences[] = ['icon' => 'x-lg', 'text' => s("<b>Son relevé</b> sera effacé.")];
		}

		if($eCollect['word'] !== NULL) {
			$consequences[] = ['icon' => 'x-lg', 'text' => s("<b>Le mot joint au relevé</b> sera effacé.")];
		}

		return new \Panel(
			id: 'panel-quotation-collect-delete',
			title: s("Supprimer la collecte ?"),
			subTitle: encode($eCollect['name']),
			body: \main\DesignUi::getWeigh(
				'danger',
				'trash',
				NULL,
				NULL,
				$consequences,
				[
					s("Les prix envoyés par les fermes restent dans les relevés de prix du réseau."),
					s("Les autres collectes ne changent pas."),
				],
				FALSE
			).self::getWeighButtons('<a data-ajax="/quotation/community:doDeleteCollect" post-id="'.$eStructureCommunity['id'].'" post-collect="'.$eCollect['id'].'" class="btn btn-danger">'.s("Supprimer").'</a>')
		);

	}

	/**
	 * La relance, le seul des quatre gestes qui ne vise pas tout le périmètre : son décompte est
	 * celui du bouton qui l'ouvre, et le panneau dit qui en sort.
	 */
	public function remindCollect(\structure\Structure $eStructureCommunity, Collect $eCollect, int $remindable, \mail\Customize $eCustomize): \Panel {

		return new \Panel(
			id: 'panel-quotation-collect-remind',
			title: p("Relancer une ferme ?", "Relancer {value} fermes ?", $remindable),
			subTitle: encode($eCollect['name']),
			body: \main\DesignUi::getWeigh(
				'info',
				'arrow-repeat',
				NULL,
				NULL,
				[
					['icon' => 'envelope', 'text' => p("<b>Une ferme</b> recevra un nouvel e-mail avec son lien de saisie.", "<b>{value} fermes</b> recevront un nouvel e-mail avec leur lien de saisie.", $remindable)],
				],
				[
					s("Les fermes qui ont déjà répondu ne reçoivent rien."),
					s("Celles qui ont reçu la demande ou une relance il y a moins de {value} jours non plus.", QuotationSetting::REMINDER_DELAY),
					s("La collecte reste ouverte jusqu'au {value}.", \util\DateUi::numeric($eCollect['endsAt'], \util\DateUi::DATE)),
				],
				NULL
			).self::getWeighButtons('<a data-ajax="/quotation/community:doRemind" post-id="'.$eStructureCommunity['id'].'" post-collect="'.$eCollect['id'].'" class="btn btn-primary">'.s("Envoyer la relance").'</a>').
			new MailUi()->getCollectMail(CommunityMail::CUSTOMIZE_REMINDER, $eCollect, $eCustomize, s("L'e-mail envoyé"))
		);

	}

	/**
	 * Le panneau qui écrit aux fermes cochées dans la section Fermes, sur la forme du panneau qui
	 * personnalise un e-mail (`mail\CustomizeUi::getForm()`) : le titre et le contenu, puis l'e-mail
	 * tel qu'il partira, que la saisie redemande au serveur (`MailCustomize`, `doWritePreview`).
	 * Les cases se repostent avec l'envoi, qui relit les destinataires : `$recipients` porte une case
	 * par adresse (`CommunityLib::getMessageRecipients()`).
	 */
	public function writeCollect(\structure\Structure $eStructureCommunity, Collect $eCollect, array $recipients, \mail\Customize $eCustomize): \Panel {

		\Asset::css('mail', 'mail.css');
		\Asset::js('mail', 'customize.js');

		$count = count($recipients);

		$list = '<ul class="util-annotation mb-0">';
			foreach($recipients as $recipient) {
				$list .= '<li>'.encode($recipient['name']).', '.encode($recipient['email']).'</li>';
			}
		$list .= '</ul>';

		$form = new \util\FormUi(['columns' => 1]);

		$h = $form->openAjax('/quotation/community:doWrite', ['data-preview' => '/quotation/community:doWritePreview', 'onrender' => 'MailCustomize.init(this)']);

			$h .= '<div class="util-cards util-cards-2 util-cards-start mail-customize">';

				$h .= '<div>';

					$h .= $form->hidden('id', $eStructureCommunity);
					$h .= $form->hidden('collect', $eCollect);

					foreach($recipients as $recipient) {
						$h .= $form->hidden('ids[]', $recipient['key']);
					}

					$h .= $form->dynamicGroup($eCustomize, 'subject');
					$h .= $form->dynamicGroup($eCustomize, 'template');

					$h .= \main\DesignUi::getWeigh(
						'info',
						'chat-left-text',
						NULL,
						NULL,
						[
							['icon' => 'envelope', 'title' => p("<b>Une ferme</b> recevra cet e-mail, sans son lien de saisie.", "<b>{value} fermes</b> recevront cet e-mail, sans leur lien de saisie.", $count), 'text' => $list],
							['icon' => 'reply', 'text' => s("Il part au nom de <b>{network}</b>, et les réponses arriveront à {email}.", ['network' => encode($eStructureCommunity['name']), 'email' => encode($eStructureCommunity['legalEmail'])])],
						],
						[
							$eCollect->isOpen() ?
								s("Cet e-mail ne repousse pas la prochaine relance.") :
								s("La collecte reste terminée, et son relevé ne change pas."),
						],
						NULL,
						self::getWeighButtons($form->submit(s("Envoyer l'e-mail"), ['data-waiter' => s("Envoi...")]))
					);

				$h .= '</div>';

				$h .= $this->getWritePreview($eStructureCommunity, $eCustomize);

			$h .= '</div>';

		$h .= $form->close();

		return new \Panel(
			id: 'panel-quotation-collect-write',
			title: p("Écrire à une ferme", "Écrire à {value} fermes", $count),
			subTitle: encode($eCollect['name']),
			body: $h
		);

	}

	/**
	 * L'e-mail du panneau tel qu'il partira, rendu par l'envoi lui-même (`MailUi::getCommunityMessageMail()`).
	 * Il est mis en forme par le logiciel (`\main\MailSoftwareUi`), que le bandeau et la signature
	 * réglés par la structure ne touchent pas : l'aperçu ne renvoie donc pas à leur réglage.
	 */
	public function getWritePreview(\structure\Structure $eStructureCommunity, \mail\Customize $eCustomize): string {
		return new \mail\CustomizeUi()->getPreview($eCustomize, new MailUi()->getCommunityMessageMail($eStructureCommunity, $eCustomize['subject'], $eCustomize['template']), withConfiguration: FALSE);
	}

	/**
	 * Le geste qui amène des fermes dans la collecte : leur écrire. L'adresse à leur donner est sur la
	 * fiche de la collecte (`getAddressItem()`).
	 */
	public function getRespondentsActions(\structure\Structure $eStructureCommunity, Collect $eCollect): string {

		if($eCollect->acceptAsk() === FALSE) {
			return '<a class="btn btn-outline-primary disabled">'.s("Inviter des fermes").'</a>';
		}

		return '<a href="/quotation/community:inviteCollect?id='.$eStructureCommunity['id'].'&collect='.$eCollect['id'].'" class="btn btn-outline-primary">'.s("Inviter des fermes").'</a>';

	}

	public function inviteCollect(\structure\Structure $eStructureCommunity, Collect $eCollect, \mail\Customize $eCustomize): \Panel {

		$form = new \util\FormUi();

		$h = $form->openAjax('/quotation/community:doInvite');

			$h .= $form->hidden('id', $eStructureCommunity);
			$h .= $form->hidden('collect', $eCollect);

			$h .= $form->group(
				s("Adresses e-mail des fermes").\util\FormUi::info(s("Une adresse par ligne, ou plusieurs séparées par des virgules")),
				$form->textarea('emails', NULL, ['rows' => 8]),
				['data-wrapper' => 'emails']
			);

			$h .= $form->group(content: $form->submit(s("Envoyer les invitations"), ['data-waiter' => s("Envoi...")]));

		$h .= $form->close();

		$h .= new MailUi()->getCollectMail(CommunityMail::CUSTOMIZE_INVITATION, $eCollect, $eCustomize, s("L'e-mail envoyé"));

		return new \Panel(
			id: 'panel-quotation-collect-invite',
			title: s("Inviter des fermes"),
			subTitle: encode($eCollect['name']),
			body: $h
		);

	}

	/**
	 * Les prix gelés d'une collecte terminée, une zone et un circuit à la fois. Tant qu'il n'y en a
	 * pas, le titre reste sans compteur et le bloc vide dit quand ils viendront ou pourquoi il n'y en
	 * a pas (`getPricesEmpty()`), comme dans l'onglet Régions.
	 *
	 * La zone lue (`PdfLib::getCollectResultZone()`) range sous ses prix, repliées, les cotations que
	 * le réseau publie et qu'elle tait ; une zone muette sur ce circuit garde son titre sans compteur
	 * et ses puces, d'où l'on choisit une autre zone. « Sans écrêtage » ne se lit que sur le réseau.
	 * `$reading` se pose sous le titre, que la collecte ait des prix ou non.
	 */
	public function getPrices(\structure\Structure $eStructureCommunity, \structure\Community $eCommunity, Collect $eCollect, string $reading = ''): string {

		if($eCollect['cQuotationPublished']->empty()) {
			return $this->getPricesTitle().$reading.$this->getPricesEmpty($eStructureCommunity, $eCollect, $eCollect->getMinimum($eCommunity));
		}

		$zone = $eCollect['zone'];
		$cQuotation = $zone['cQuotation'];
		$network = ($zone['area'] === (string)$eStructureCommunity['id']);

		$types = $eCollect['circuits'];

		$h = \main\DesignUi::getTitle(
			NULL,
			'<div><h3'.$this->getPricesTitleTaxes($eCollect['type']).'>'.s("Prix").($cQuotation->empty() ? '' : ' '.\main\DesignUi::getCounter($cQuotation->count())).'</h3></div>',
			'<div class="flex-buttons quotation-prices-actions">'.
				(count($eCollect['zones']) > 1 ? $this->getPriceZoneChip($eStructureCommunity, $eCollect, $zone['area']) : '').
				(count($types) > 1 ? $this->getPriceChip($eStructureCommunity, $eCollect, $types, $zone['area']) : '').
				PdfUi::getCollectLink($eStructureCommunity, $types, $eCollect, self::urlReading($eStructureCommunity, $eCollect, 'spreadsheet')).
			'</div>',
			'mt-2'
		);

		return $h.$reading.$this->getPriceTable($cQuotation, $eCollect['type'], extremes: $network, cQuotationBelow: $zone['cQuotationBelow'], minimum: $eCollect->getMinimum($eCommunity));

	}

	/**
	 * Les prix de la collecte en tableur, pour `\util\XlsxLib::build()` : une feuille par circuit, un
	 * bloc de colonnes par zone qui y publie (`PdfLib::getCollectSheets()`), le nom de la zone sur la
	 * première ligne au-dessus de son bloc, les noms des colonnes sur la deuxième, puis une ligne par
	 * cotation. Les colonnes sont celles de l'écran, et celles du réseau seul portent les extrêmes
	 * sans écrêtage. Une zone qui tait la cotation, ou une borne absente, laisse sa cellule vide :
	 * le tableur ne fusionne aucune cellule, d'où le nom de zone sur la seule première colonne du bloc.
	 */
	public function getXlsx(\structure\Structure $eStructureCommunity, array $sheets): array {

		$pdfUi = new PdfUi();

		$xlsx = [];

		foreach($sheets as $type => $sheet) {

			$property = match($type) {
				Reference::PRIVATE => 'resultPrivate',
				Reference::PRO => 'resultPro',
			};

			$rowZones = [NULL, NULL];
			$rowColumns = [s("Produit"), s("Unité")];

			foreach($sheet['zones'] as $zone) {

				$columns = $this->getXlsxColumns($type, $zone['area'] === (string)$eStructureCommunity['id']);

				$rowZones = array_merge($rowZones, [$pdfUi->getCollectAreaName($eStructureCommunity, $zone['area'])], array_fill(0, count($columns) - 1, NULL));
				$rowColumns = array_merge($rowColumns, $columns);

			}

			$rows = [$rowZones, $rowColumns];

			foreach($sheet['cQuotation'] as $quotationId => $eQuotation) {

				$row = [
					$eQuotation['name'],
					$eQuotation['unit']['singular'],
				];

				foreach($sheet['zones'] as $zone) {

					$extremes = ($zone['area'] === (string)$eStructureCommunity['id']);

					if($zone['cQuotation']->offsetExists($quotationId) === FALSE) {
						$row = array_merge($row, array_fill(0, count($this->getXlsxColumns($type, $extremes)), NULL));
						continue;
					}

					$result = $zone['cQuotation'][$quotationId][$property];

					$row = array_merge($row, [$result['price'], $result['min'], $result['max']], $extremes ? [$result['lowest'], $result['highest']] : [], [$result['n']]);

				}

				$rows[] = $row;

			}

			$xlsx[$this->getPriceCircuit($type)] = ['rows' => $rows, 'bold' => [0, 1]];

		}

		return $xlsx;

	}

	private function getXlsxColumns(string $type, bool $extremes): array {

		return array_merge(
			[
				s("Prix {taxes} (€)", ['taxes' => $this->getPriceTaxes($type)]),
				s("Fourchette basse (€)"),
				s("Fourchette haute (€)"),
			],
			$extremes ? [
				s("Sans écrêtage, plus bas (€)"),
				s("Sans écrêtage, plus haut (€)"),
			] : [],
			[
				s("Producteurs"),
			]
		);

	}

	private function getPricesTitle(): string {

		$h = \main\DesignUi::getTitle(NULL, '<div><h3>'.s("Prix").'</h3></div>', class: 'mt-2');

		return $h;

	}

	private function getPricesLater(Collect $eCollect): string {
		return \main\DesignUi::getBlockEmpty(s("Les prix seront calculés au plus tard le {value}", \util\DateUi::numeric($eCollect->getPricesDate(), \util\DateUi::DAY_MONTH)));
	}

	/** Le choix du circuit lu, quand la collecte en publie deux. La zone lue ne change pas, ni la place dans la page. */
	private function getPriceChip(\structure\Structure $eStructureCommunity, Collect $eCollect, array $types, string $area): string {

		$options = [];

		foreach($types as $type) {
			$options[] = [self::urlPrices($eStructureCommunity, $eCollect, $type, $area), $this->getPriceCircuit($type), $type === $eCollect['type'], NULL, ['data-ajax-keep-scroll']];
		}

		return new ResultUi()->getChip($this->getPriceCircuit($eCollect['type']), 'is-active', $options, s("Circuit"));

	}

	/**
	 * Le choix de la zone lue, comme la zone de la fiche d'une cotation (`ResultUi::getAreaChip()`) :
	 * le réseau, ses régions, ses départements, chacun avec ses producteurs sur le circuit lu. Le
	 * circuit lu ne change pas, ni la place dans la page.
	 */
	private function getPriceZoneChip(\structure\Structure $eStructureCommunity, Collect $eCollect, string $areaSelected): string {

		$pdfUi = new PdfUi();

		$options = [];

		foreach($eCollect['zones'] as $zone) {

			$label = encode($pdfUi->getCollectAreaName($eStructureCommunity, $zone['area']));

			if($zone['respondents'] !== NULL) {
				$label .= ' <span class="opacity-75">'.p("{value} ferme", "{value} fermes", $zone['respondents']).'</span>';
			}

			$options[] = [self::urlPrices($eStructureCommunity, $eCollect, $eCollect['type'], $zone['area']), $label, $zone['area'] === $areaSelected, NULL, ['data-ajax-keep-scroll']];

		}

		return new ResultUi()->getChip($pdfUi->getCollectAreaName($eStructureCommunity, $areaSelected), 'is-active', $options, s("Zone"));

	}

	/** Les Résultats d'une collecte sur un circuit et dans une zone ; le réseau se lit sans zone dans l'adresse. */
	private static function urlPrices(\structure\Structure $eStructureCommunity, Collect $eCollect, string $type, string $area): string {

		$query = ['type' => $type];

		if($area !== (string)$eStructureCommunity['id']) {
			$query['area'] = $area;
		}

		return self::url($eStructureCommunity, $eCollect).'?'.http_build_query($query);

	}

	private function getPriceCircuit(string $type): string {

		return match($type) {
			Reference::PRIVATE => s("Vente directe"),
			Reference::PRO => s("Vente en magasin"),
		};

	}

	/**
	 * Le titre du tableau des prix dit au téléphone si les prix sont TTC ou HT : la tête qui le
	 * dit au bureau part avec ses colonnes, et un attribut évite d'écrire la mention deux fois.
	 */
	private function getPricesTitleTaxes(string $type): string {
		return ' class="quotation-collect-taxes" data-taxes="'.$this->getPriceTaxes($type).'"';
	}

	private function getPriceTaxes(string $type): string {

		return match($type) {
			Reference::PRIVATE => s("TTC"),
			Reference::PRO => s("HT"),
		};

	}

	/**
	 * Un prix qu'aucun calcul n'a pu arrêter, faute de contributeurs assez nombreux. Le tiret est
	 * celui de la mercuriale (`quotation/ui/Table.u.php`), qui dit la même absence.
	 */
	private static function getPriceMissing(): string {
		return \util\TextUi::none();
	}

	/**
	 * Une fourchette sans bornes distinctes, ou des extrêmes qui se rejoignent : la cellule reste vide
	 * au bureau, sous la tête de sa colonne, et porte le tiret au téléphone, sans quoi les repères
	 * suivants changeraient de place d'un rang à l'autre.
	 */
	private static function getPriceRangeEmpty(): string {
		// Le tiret, sans jumeau : le socle retire une cellule vide du rang empilé, et le CSS ne peut
		// écrire le tiret qu'en la gardant.
		return '<span class="hide-md-up">'.self::getPriceMissing().'</span>';
	}

	/**
	 * Un circuit, quatre colonnes, et une cinquième pour l'administrateur, « Sans écrêtage ».
	 *
	 * La grille est celle de la mercuriale, dans son modificateur de collecte : son repli entre
	 * 768 et 991 px est écrit une fois pour toute la famille. « Producteurs » est le mot de la
	 * mercuriale pour cette colonne, et c'est le même objet.
	 *
	 * Sous 768 px, chaque cotation est un rang (`util-table-stack-compact`) : le nom et le prix
	 * sur la première rangée, les repères dessous, que la tête nomme une fois pour toute la liste
	 * (`util-table-stack-headed`). Le titre de chaque filière, que le bureau n'a pas, dit où l'on est
	 * dans une liste qui ne se parcourt plus d'un coup d'œil.
	 *
	 * Les cotations qu'une zone tait (`$cQuotationBelow`) suivent ses prix dans un groupe replié, sous
	 * le seuil du relevé, sans filière : elles n'ont qu'un nom et le tiret de la mercuriale.
	 */
	private function getPriceTable(\Collection $cQuotation, string $type, bool $own = FALSE, bool $contributor = TRUE, bool $extremes = FALSE, \Collection $cQuotationBelow = new \Collection(), int $minimum = 0): string {

		$taxes = $this->getPriceTaxes($type);

		$tableUi = new TableUi();

		$h = '<div class="util-table util-table-even util-table-hover util-table-sticky util-table-stack util-table-stack-compact util-table-stack-headed util-list-cards quotation-table is-collect'.($own ? ' is-collect-own' : '').($extremes ? ' is-collect-untrimmed' : '').' mb-2">';

			// Une zone qui ne publie rien sur ce circuit n'a que le groupe replié, dont les rangs n'ont qu'un nom et
			// le tiret : une tête y nommerait des colonnes qu'aucun rang ne remplit.
			if($cQuotation->notEmpty()) {

				// Au bout de la seconde rangée du téléphone, sous le prix
				if($extremes) {
					$belowEnd = s("Sans écrêtage");
				} else if($own and $contributor) {
					$belowEnd = s("Votre écart");
				} else {
					$belowEnd = '';
				}

				$h .= '<div class="util-table-head">';
					$h .= '<div class="quotation-table-plant util-table-stack-headed-subject">'.s("Produit").\main\DesignUi::getHeadBelow($contributor ? s("Fourchette") : '').'</div>';
					$h .= '<div class="quotation-table-price text-end">'.s("Prix").'<div class="quotation-table-taxes util-table-stack-table-only">'.$taxes.'</div>'.\main\DesignUi::getHeadBelow($belowEnd).'</div>';
					$h .= '<div class="quotation-table-range util-table-stack-table-only text-end">'.s("Fourchette").'</div>';

					if($extremes) {
						$h .= '<div class="quotation-table-range quotation-table-untrimmed util-table-stack-table-only text-end">'.s("Sans écrêtage").'</div>';
					}

					$h .= '<div class="quotation-table-structures util-table-stack-table-only text-end">'.s("Producteurs").'</div>';

					if($own) {
						$h .= '<div class="quotation-table-position util-table-stack-table-only text-end">'.s("Votre position").'</div>';
						$h .= '<div class="quotation-table-deviation util-table-stack-table-only text-end">'.s("Votre écart").'</div>';
					}

				$h .= '</div>';

			}

			// Les cotations arrivent rangées par filière (`SuggestionLib::sortByPlant()`).
			foreach($cQuotation->getColumnCollection('sector', 'sector') as $eSector) {

				$cQuotationSector = $cQuotation->find(fn(Quotation $eQuotation) => $eQuotation['sector']->is($eSector));

				// Le titre de la filière, sans jumeau : le bureau garde sa disposition, sa tête de colonnes et ses rangs
				// dans l'ordre des filières (décidé le 2026-11-10) ; au téléphone, le nom de la filière, qui change à
				// chaque groupe et occupe un rang à lui, ne se tire d'aucun attribut d'un rang de prix.
				$h .= '<div class="util-table-title hide-md-up">'.SectorUi::getLabel($eSector).' '.\main\DesignUi::getCounter($cQuotationSector->count()).'</div>';

				foreach($cQuotationSector as $eQuotation) {
					$h .= $this->getPriceRow($tableUi, $eQuotation, $type, $own, $contributor, $extremes);
				}

			}

			if($cQuotationBelow->notEmpty()) {

				$h .= \main\DesignUi::getStackGroup(s("Moins de {value} fermes", $minimum), $cQuotationBelow->count(), open: FALSE, layout: 'title');

				foreach($cQuotationBelow as $eQuotation) {
					$h .= $this->getPriceRowBelow($eQuotation);
				}

			}

		$h .= '</div>';

		return $h;

	}

	private function getPriceName(Quotation $eQuotation): string {

		$h = '<div class="quotation-table-plant">';
			$h .= '<div class="quotation-table-name">';
				$h .= '<span>'.encode($eQuotation['name']).'</span>';
				$h .= ' <span class="quotation-table-unit">'.s("par {unit}", ['unit' => encode($eQuotation['unit']['singular'])]).'</span>';
			$h .= '</div>';
		$h .= '</div>';

		return $h;

	}

	/**
	 * Une cotation qu'une zone tait : son nom et le tiret, rien d'autre. Aucun effectif sous le seuil
	 * n'est figé, ni par zone ni par cotation : le gel n'écrit que les prix publiés.
	 */
	private function getPriceRowBelow(Quotation $eQuotation): string {

		$h = '<div class="util-table-row quotation-table-row util-table-group-sub hide">';

			$h .= $this->getPriceName($eQuotation);

			$h .= '<div class="quotation-table-price util-table-stack-action text-end">'.self::getPriceMissing().'</div>';
			$h .= '<div class="quotation-table-range text-end color-muted"></div>';
			$h .= '<div class="quotation-table-structures text-end"></div>';

		$h .= '</div>';

		return $h;

	}

	private function getPriceRow(TableUi $tableUi, Quotation $eQuotation, string $type, bool $own, bool $contributor, bool $extremes): string {

		$result = $eQuotation[match($type) {
			Reference::PRIVATE => 'resultPrivate',
			Reference::PRO => 'resultPro',
		}];

		$h = '<div class="util-table-row quotation-table-row">';

			$h .= $this->getPriceName($eQuotation);

			$h .= '<div class="quotation-table-price util-table-stack-action text-end">';
				$h .= '<b>'.\util\TextUi::money($result['price'], precision: 2).'</b>';
			$h .= '</div>';

			// Réservée, la fourchette porte la trame de la position et de l'écart, que le téléphone
			// ne montre pas : elle n'y apprendrait rien.
			if($contributor === FALSE) {
				$h .= '<div class="quotation-table-range text-end color-muted hide-sm-down">'.new PanelUi()->getVeil().'</div>';
			} else if(self::hasPriceRange($result)) {
				$h .= '<div class="quotation-table-range text-end color-muted">';
					$h .= s("{from} à {to}", [
						'from' => \util\TextUi::money($result['min'], precision: 2),
						'to' => \util\TextUi::money($result['max'], precision: 2),
					]);
				$h .= '</div>';
			} else {
				$h .= '<div class="quotation-table-range text-end color-muted">'.self::getPriceRangeEmpty().'</div>';
			}

			if($extremes) {
				$h .= $this->getPriceUntrimmed($result);
			}

			$h .= '<div class="quotation-table-structures util-table-unit text-end" data-unit="'.p("producteur", "producteurs", $result['n']).'">'.$result['n'].'</div>';

			if($own) {
				$h .= $tableUi->getPositionCell($eQuotation, $contributor, stack: TRUE);
				$h .= $tableUi->getDeviationCell($eQuotation, $contributor, stack: TRUE);
			}

		$h .= '</div>';

		return $h;

	}

	/**
	 * Une fourchette ne sort que si elle apprend quelque chose, à l'écran comme dans les relevés
	 * (`PdfUi`) et la comparaison des départements (`RegionLib::getCollectRanges()`).
	 *
	 * Des bornes qui se rejoignent répètent le prix au centime près, et le lecteur a déjà le prix
	 * au-dessus. Le cas n'est pas théorique : sur les arrêtés de réseau, l'écart le plus faible
	 * mesuré le 03/10 est de neuf centimes, et un réseau cote dès cinq fermes. Comparées au
	 * centime, l'unité de l'affichage : une moyenne écrêtée peut laisser deux bornes qui ne
	 * diffèrent qu'au-delà.
	 */
	public static function hasPriceRange(array $result): bool {
		return ($result['min'] !== NULL and $result['max'] !== NULL and round($result['min'], 2) !== round($result['max'], 2));
	}

	/**
	 * Le plus bas et le plus haut prix déclarés, avant le ratio et l'écrêtage, que seul
	 * l'administrateur du réseau lit. Des extrêmes qui se rejoignent se lisent comme une
	 * fourchette sans bornes distinctes ; des extrêmes jamais écrits, sur un prix gelé avant
	 * qu'ils ne le soient, prennent le tiret de la mercuriale.
	 */
	private function getPriceUntrimmed(array $result): string {

		if($result['lowest'] === NULL) {
			$value = self::getPriceMissing();
		} else if($result['lowest'] < $result['highest']) {
			$value = s("{from} à {to}", [
				'from' => \util\TextUi::money($result['lowest'], precision: 2),
				'to' => \util\TextUi::money($result['highest'], precision: 2),
			]);
		} else {
			$value = self::getPriceRangeEmpty();
		}

		return '<div class="quotation-table-range quotation-table-untrimmed util-table-stack-action util-table-stack-action-below text-end color-muted">'.$value.'</div>';

	}

	/**
	 * Le bloc vide d'une collecte terminée sans prix, sur tous les écrans qui les lisent.
	 */
	public function getPricesEmpty(\structure\Structure $eStructureCommunity, Collect $eCollect, int $minimum): string {

		[$title, $text] = $this->getPricesEmptyTexts($eStructureCommunity, $eCollect, $minimum);

		return \main\DesignUi::getBlockEmpty($title, $text);

	}

	/**
	 * Pourquoi une collecte terminée ne publie aucun prix, sur tous les écrans qui les lisent, en
	 * `[titre, phrase]`.
	 *
	 * Annoncer un calcul à une date suppose qu'une agrégation tourne : `aggregated` dit qu'elle a
	 * déjà produit un arrêté quelque part. Sous le seuil du réseau, le décompte donne la cause ; au
	 * dessus, la phrase donne la règle sans affirmer de cause, un produit sans assez de fermes et un
	 * détail purgé avant le gel laissant la même collecte figée sans prix.
	 */
	private function getPricesEmptyTexts(\structure\Structure $eStructureCommunity, Collect $eCollect, int $minimum): array {

		if($eCollect->isPricesPending()) {

			if($eCollect['aggregated'] === FALSE) {
				return [s("Pas encore de prix"), ''];
			}

			return [s("Pas encore de prix"), $eCollect->isPricesLate() ?
				s("Ils seront calculés dans les prochains jours.") :
				s("Ils seront calculés le {value}.", \util\DateUi::numeric($eCollect->getPricesDate(), \util\DateUi::DAY_MONTH))
			];

		}

		if($eCollect['answers']['answered'] === 0) {
			return [s("Pas de prix"), s("Aucune ferme du réseau n'a renseigné de prix pendant cette collecte.")];
		}

		if($eCollect['answers']['answered'] < $minimum) {
			return [s("Pas de prix"), s("Trop peu de fermes ont répondu. Il en faut {minimum} sur un même produit pour publier un prix.", ['minimum' => $minimum])];
		}

		return [s("Pas de prix"), s("Il faut {minimum} fermes {of} sur une même cotation pour publier un prix.", [
			'minimum' => $minimum,
			'of' => \structure\StructureUi::getText($eStructureCommunity, 'of'),
		])];

	}

	/**
	 * Sous le titre des prix, ce qui les a calculés : les fermes, puis les réglages, et le geste qui change les
	 * réglages tant que le relevé n'est pas parti.
	 *
	 * Une collecte gelée avant que ses réponses ne soient conservées n'a pas gardé ses réglages : ceux du réseau
	 * ne disent pas avec quoi ses prix ont été calculés, et ne se montrent donc pas. Sans prix publié, les réglages n'ont
	 * rien à expliquer, et `getPricesEmptyTexts()` dit déjà le seuil ; les changer peut encore en publier.
	 */
	private function getPricesReading(\structure\Structure $eStructureCommunity, Collect $eCollect): string {

		$sentences = $eCollect->isFrozen() ? $this->getPricesCount($eCollect) : '';
		$settings = ($eCollect->isRebuildable() and $eCollect['cQuotationPublished']->notEmpty()) ? $this->getPricesSettings($eCollect) : '';

		if($sentences === '' and $eCollect->acceptRebuild() === FALSE) {
			return '';
		}

		$h = '<div class="flex-justify-space-between flex-align-center flex-wrap util-annotation mb-1">';

			$h .= '<div>';
				$h .= '<div>'.$sentences.'</div>';
				$h .= '<div>'.$settings.'</div>';
			$h .= '</div>';

			if($eCollect->acceptRebuild()) {
				$h .= '<a href="/quotation/community:rebuildCollect?id='.$eStructureCommunity['id'].'&collect='.$eCollect['id'].'" class="btn btn-sm btn-outline-primary">'.s("Modifier les réglages").'</a>';
			}

		$h .= '</div>';

		return $h;

	}

	/**
	 * Les fermes que les prix comptent, puis la date de leur calcul, ou celle de l'envoi qui les fige. Sans copie de
	 * ses réponses, une collecte ne sait dire que combien de fermes ont répondu.
	 */
	private function getPricesCount(Collect $eCollect): string {

		$sentences = [];

		if($eCollect->isRebuildable()) {

			['priced' => $priced, 'reused' => $reused] = $eCollect['contributors'];

			if($reused > 0) {
				$sentences[] = ($reused === $priced) ?
					p("Une ferme comptée, par des prix donnés avant la collecte.", "{value} fermes comptées, toutes par des prix donnés avant la collecte.", $priced) :
					s("{priced} fermes comptées, dont {reused} par des prix donnés avant la collecte.", ['priced' => $priced, 'reused' => $reused]);
			} else if($priced > 0) {
				$sentences[] = p("Une ferme comptée.", "{value} fermes comptées.", $priced);
			}

		} else if($eCollect['answers']['answered'] > 0) {
			$sentences[] = p("Une ferme a répondu.", "{value} fermes ont répondu.", $eCollect['answers']['answered']);
		}

		if($eCollect['cQuotationPublished']->notEmpty()) {

			if($eCollect->isReportStarted()) {

				// Le gel date du premier message parti : un envoi repris un autre jour ne le déplace pas.
				$reportedAt = $eCollect->isReported() ? $eCollect['reportedAt'] : $eCollect['report']['sentAt'];
				$sentences[] = \Asset::icon('lock').' '.s("Prix figés par l'envoi du {value}.", \util\DateUi::numeric($reportedAt, \util\DateUi::DATE));

			} else if($eCollect->isRebuilt()) {
				$sentences[] = s("Prix recalculés le {value}.", \util\DateUi::numeric($eCollect['builtAt'], \util\DateUi::DATE));
			} else if($eCollect->isRebuildable()) {
				$sentences[] = s("Prix calculés le {value}.", \util\DateUi::numeric($eCollect['builtAt'], \util\DateUi::DATE));
			} else {
				$sentences[] = s("Prix calculés le {value}, sans recalcul possible.", \util\DateUi::numeric($eCollect['builtAt'], \util\DateUi::DATE));
			}

		}

		return implode(' ', $sentences);

	}

	/**
	 * Les réglages en phrases : le seuil et les prix écartés de chaque côté, puis les prix très éloignés quand la collecte
	 * les règle, et les fermes de la mercuriale générale, que `CollectLib::countContributors()` ne compte pas.
	 */
	private function getPricesSettings(Collect $eCollect): string {

		$settings = $eCollect['settings'];

		$sentences = [s("Il faut au moins {value} fermes pour publier un prix.", $settings['minimum'])];

		if($settings['trimLow'] > 0 and $settings['trimHigh'] > 0) {
			$sentences[] = s("Les {low} % de prix les plus bas et les {high} % les plus hauts sont écartés.", ['low' => $settings['trimLow'], 'high' => $settings['trimHigh']]);
		} else if($settings['trimLow'] > 0) {
			$sentences[] = s("Les {value} % de prix les plus bas sont écartés.", $settings['trimLow']);
		} else if($settings['trimHigh'] > 0) {
			$sentences[] = s("Les {value} % de prix les plus hauts sont écartés.", $settings['trimHigh']);
		}

		if($settings['ratioHigh'] !== NULL) {
			$sentences[] = s("Les prix au-dessus de {high} fois la moyenne, ou en dessous de la moyenne divisée par {low}, sont écartés.", ['high' => \util\TextUi::number($settings['ratioHigh'], 2), 'low' => \util\TextUi::number($settings['ratioLow'], 2)]);
		}

		if($settings['outside'] and $eCollect['outsideStructures'] > 0) {
			$sentences[] = p("Une ferme de la mercuriale générale compte en plus.", "{value} fermes de la mercuriale générale comptent en plus.", $eCollect['outsideStructures']);
		}

		return implode(' ', $sentences);

	}

	/**
	 * Les réglages d'une collecte, pour elle seule. Gelée, la collecte reconstruit son relevé sur les
	 * réponses que le gel a conservées ; pas encore, elle garde les réglages pour le gel.
	 */
	public function rebuildCollect(\structure\Structure $eStructureCommunity, Collect $eCollect): \Panel {

		// La case des facteurs (`CommunityUi::getRatioField()`) et l'aperçu en ont besoin, et le
		// panneau peut s'ouvrir seul, par son adresse.
		\Asset::js('quotation', 'community.js');
		\Asset::js('quotation', 'collect.js');

		$form = new \util\FormUi();

		$h = $form->hidden('id', $eStructureCommunity);
		$h .= $form->hidden('collect', $eCollect);

		$outside = $eCollect->isFrozen() ? $this->getOutside($eCollect) : '';

		// trimHigh et ratioLow ne sont pas de la liste : leurs jumelles rendent les deux champs
		// d'un seul groupe.
		$h .= $form->dynamicGroups($eCollect, ['minimum', 'trimLow', 'ratioHigh', 'outside'], [
			'outside' => function(\PropertyDescriber $d) use($outside) {
				$d->after = $outside;
			},
		]);

		if($eCollect->isFrozen()) {

			$h .= $this->getPreview($eCollect);

			$h .= \main\DesignUi::getWeigh(
				'info',
				'arrow-repeat',
				NULL,
				NULL,
				[
					['icon' => 'arrow-repeat', 'text' => s("<b>Les prix</b> sont recalculés sur les réponses de la collecte, avec ces réglages.")],
					['icon' => 'file-pdf', 'text' => s("<b>Le relevé en PDF</b> suit les nouveaux prix.")],
				],
				[
					s("Aucun e-mail ne part."),
					s("Les réglages du réseau ne changent pas."),
				],
				TRUE
			);

			$submit = s("Reconstruire le relevé");

		} else {

			$h .= \main\DesignUi::getWeigh(
				'info',
				'sliders',
				NULL,
				NULL,
				[
					['icon' => 'calendar-check', 'text' => s("<b>Le relevé</b> sera construit avec ces réglages le {value}.", \util\DateUi::numeric($eCollect->getPricesDate(), \util\DateUi::DATE))],
				],
				[
					s("Aucun e-mail ne part."),
					s("Les réglages du réseau ne changent pas."),
				],
				TRUE
			);

			$submit = s("Enregistrer les réglages");

		}

		// Le bouton reste en vue au pied du panneau : sur un téléphone, l'aperçu le repousserait loin
		// sous les réglages.
		return new \Panel(
			id: 'panel-quotation-collect-rebuild',
			title: s("Réglages du relevé"),
			subTitle: encode(self::getName($eCollect)),
			dialogOpen: $form->openAjax('/quotation/community:doRebuildCollect', ['id' => 'quotation-collect-rebuild', 'class' => 'panel-dialog']),
			dialogClose: $form->close(),
			body: $h,
			footer: $form->submit($submit, ['class' => 'btn btn-primary'])
		);

	}

	/**
	 * Combien de fermes hors réseau le choix concerne, sous le choix de les inclure. Une collecte en
	 * agriculture biologique ne compte que les fermes de ce mode (`ReferenceLib::getCollectRows()`).
	 */
	private function getOutside(Collect $eCollect): string {

		if($eCollect['organic'] === Collect::YES) {

			if($eCollect['outsideStructures'] === 0) {
				return \util\FormUi::info(s("Aucune autre ferme en agriculture biologique des départements de la collecte ne partage ses prix avec la mercuriale générale."));
			}

			return \util\FormUi::info(p("Une autre ferme en agriculture biologique des départements de la collecte partage ses prix avec la mercuriale générale.", "{value} autres fermes en agriculture biologique des départements de la collecte partagent leurs prix avec la mercuriale générale.", $eCollect['outsideStructures']));

		}

		if($eCollect['outsideStructures'] === 0) {
			return \util\FormUi::info(s("Aucune autre ferme des départements de la collecte ne partage ses prix avec la mercuriale générale."));
		}

		return \util\FormUi::info(p("Une autre ferme des départements de la collecte partage ses prix avec la mercuriale générale.", "{value} autres fermes des départements de la collecte partagent leurs prix avec la mercuriale générale.", $eCollect['outsideStructures']));

	}

	/**
	 * Ce que le relevé deviendrait avec les réglages du formulaire, face à celui qui est publié. Il
	 * suit la saisie (`QuotationCollect.refreshPreview()`), et seul lui est réécrit.
	 */
	public function getPreview(Collect $eCollect): string {

		$changesMoved = $eCollect['preview']['moved'];
		$changesOther = array_merge($eCollect['preview']['new'], $eCollect['preview']['removed']);

		$h = '<div id="quotation-collect-preview" class="util-card mb-2">';

			$h .= '<div class="util-card-title">'.s("Ce que ces réglages changent au relevé").'</div>';

			if($changesMoved === [] and $changesOther === []) {

				$h .= '<div class="util-empty">'.s("Aucun prix publié ne change avec ces réglages.").'</div>';

			} else {

				$rowsMoved = self::CHANGES_MOVED_ROWS + max(0, self::CHANGES_OTHER_ROWS - count($changesOther));
				$rowsOther = self::CHANGES_OTHER_ROWS + max(0, self::CHANGES_MOVED_ROWS - count($changesMoved));

				$shownMoved = array_slice($changesMoved, 0, $rowsMoved);
				$shownOther = array_slice($changesOther, 0, $rowsOther);

				$rest = count($changesMoved) + count($changesOther) - count($shownMoved) - count($shownOther);

				$h .= '<p class="color-muted">'.s("Sur la vente directe, tous modes de production confondus.").'</p>';

				$h .= '<div class="util-table util-table-even util-table-stack util-table-stack-compact util-table-stack-headed quotation-preview quotation-preview-short">';

					$h .= '<div class="util-table-head">';
						$h .= '<div class="util-table-stack-headed-subject">'.s("Cotation").'</div>';
						$h .= '<div class="util-table-stack-table-only text-end">'.s("Fermes").'</div>';
						$h .= '<div class="util-table-stack-table-only text-end">'.s("Publié").'</div>';
						$h .= '<div class="text-end">'.s("Après").\main\DesignUi::getHeadBelow(s("Publié")).'</div>';
					$h .= '</div>';

					foreach(array_merge($shownMoved, $shownOther) as $row) {
						$h .= $this->getChangeRow($row);
					}

					if($rest > 0) {
						$h .= '<div class="util-table-full color-muted">'.p("Et une autre cotation.", "Et {value} autres cotations.", $rest).'</div>';
					}

				$h .= '</div>';

			}

		$h .= '</div>';

		return $h;

	}

	private function getChangeRow(array $row): string {

		$eQuotation = $row['eQuotation'];

		$h = '<div class="util-table-row">';

			$h .= '<div>'.encode($eQuotation['name']).' <span class="color-muted">'.s("par {value}", encode($eQuotation['unit']['singular'])).'</span></div>';

			$h .= '<div class="util-table-stack-muted text-end">';
				if($row['structuresAfter'] === NULL) {
					$h .= '<span class="color-muted">'.self::getStructuresUnit($row['structuresBefore']).' →</span> '.\util\TextUi::none();
				} else {
					if($row['structuresBefore'] !== NULL and $row['structuresBefore'] !== $row['structuresAfter']) {
						$h .= '<span class="color-muted">'.$row['structuresBefore'].' →</span> ';
					}
					$h .= self::getStructuresUnit($row['structuresAfter']);
				}
			$h .= '</div>';

			$h .= '<div class="util-table-stack-action util-table-stack-action-below util-table-stack-muted text-end">';
				$h .= ($row['before'] === NULL) ? \util\TextUi::none() : \util\TextUi::money($row['before'], precision: 2);
			$h .= '</div>';

			$h .= '<div class="util-table-stack-action text-end">';
				if($row['after'] === NULL) {
					$h .= \util\TextUi::none().' <span class="badge badge-info">'.s("Retiré").'</span>';
				} else {
					$h .= '<b>'.\util\TextUi::money($row['after'], precision: 2).'</b>';
					$h .= $this->getChangeChip($row);
				}
			$h .= '</div>';

		$h .= '</div>';

		return $h;

	}

	/** Un nombre de fermes, que le téléphone suit de son unité : la colonne du bureau la dit déjà. */
	public static function getStructuresUnit(int $structures): string {
		return '<span class="util-table-unit" data-unit="'.p("ferme", "fermes", $structures).'">'.$structures.'</span>';
	}

	private function getChangeChip(array $row): string {

		if($row['before'] === NULL) {
			return ' <span class="badge badge-info">'.s("Nouveau").'</span>';
		}

		$gap = round($row['after'] - $row['before'], 2);

		if($gap === 0.0) {
			return '';
		}

		return ' '.ChartUi::getGapChip($gap, (($gap > 0) ? '+' : '-').\util\TextUi::money(abs($gap), precision: 2));

	}

	/**
	 * Le mot que le réseau adresse aux fermes avec le relevé de cette collecte, sous ses prix, et le geste qui l'écrit
	 * tant que le relevé n'est pas parti.
	 */
	public function getWord(\structure\Structure $eStructureCommunity, Collect $eCollect): string {

		if($eCollect['word'] === NULL and $eCollect->acceptWord() === FALSE) {
			return '';
		}

		$update = $eCollect->acceptWord() ?
			'<a href="/quotation/community:updateWord?id='.$eStructureCommunity['id'].'&collect='.$eCollect['id'].'" class="btn btn-outline-primary">'.(($eCollect['word'] === NULL) ? s("Joindre un mot") : s("Modifier le mot")).'</a>' :
			'';

		$h = \main\DesignUi::getTitle('h3', s("Mot joint au relevé"), $update, 'mt-2');

		if($eCollect['word'] === NULL) {
			return $h;
		}

		$sent = $eCollect['report']['sent'];

		$signature = ($sent > 0)
			? p("Écrit par {author} le {date}, envoyé à une ferme avec le relevé.", "Écrit par {author} le {date}, envoyé à {value} fermes avec le relevé.", $sent, [
				'author' => \user\UserUi::name($eCollect['wordBy']),
				'date' => \util\DateUi::numeric($eCollect['wordAt'], \util\DateUi::DATE),
			])
			: s("Écrit par {author} le {date}.", [
				'author' => \user\UserUi::name($eCollect['wordBy']),
				'date' => \util\DateUi::numeric($eCollect['wordAt'], \util\DateUi::DATE),
			]);

		$h .= '<div class="util-block quotation-collect-word">';
			$h .= '<div>'.self::getWordHtml($eCollect['word']).'</div>';
			$h .= '<div class="util-annotation mt-1">'.$signature.'</div>';
		$h .= '</div>';

		return $h;

	}

	public function updateWord(\structure\Structure $eStructureCommunity, Collect $eCollect): \Panel {

		$form = new \util\FormUi();

		$h = $form->openAjax('/quotation/community:doUpdateWord');

			$h .= $form->hidden('id', $eStructureCommunity);
			$h .= $form->hidden('collect', $eCollect);

			$h .= $form->dynamicGroup($eCollect, 'word');

			$h .= $form->group(content: $form->submit(s("Enregistrer")));

		$h .= $form->close();

		return new \Panel(
			id: 'panel-quotation-collect-word',
			title: s("Mot joint au relevé"),
			body: $h
		);

	}

	public function sendReport(\structure\Structure $eStructureCommunity, Collect $eCollect, int $recipients, \mail\Customize $eCustomize): \Panel {

		$consequences = [
			['icon' => 'envelope-paper', 'text' => p("<b>Une ferme</b> recevra par e-mail le relevé de la collecte en PDF.", "<b>{value} fermes</b> recevront par e-mail le relevé de la collecte en PDF.", $recipients)],
		];

		if($eCollect['word'] !== NULL) {
			$consequences[] = ['icon' => 'chat-left-text', 'text' => s("<b>Le mot</b> que vous y avez joint précédera le relevé.")];
		}

		$consequences[] = ['icon' => 'lock', 'text' => s("<b>Les réglages et les prix du relevé</b> ne changeront plus.")];

		return new \Panel(
			id: 'panel-quotation-collect-report',
			title: s("Envoyer le relevé aux fermes"),
			subTitle: encode(self::getName($eCollect)),
			body: \main\DesignUi::getWeigh('info', 'send', NULL, NULL, $consequences, [], FALSE).self::getWeighButtons('<a data-ajax="/quotation/community:doSendReport" post-id="'.$eStructureCommunity['id'].'" post-collect="'.$eCollect['id'].'" class="btn btn-primary" data-waiter>'.s("Envoyer le relevé").'</a>').
				new MailUi()->getCollectMail(CommunityMail::CUSTOMIZE_REPORT, $eCollect, $eCustomize, s("L'e-mail envoyé"))
		);

	}

	/**
	 * Le mot tel que le réseau l'a écrit : texte brut, passages à la ligne gardés. Une seule
	 * écriture pour la fiche, le document et le message.
	 */
	public static function getWordHtml(string $word): string {
		return \util\TextUi::multiline($word);
	}

	private static function getNumberRange(string $property): array {

		[$min, $max] = Collect::model()->getPropertyRange($property);

		$attributes = ['min' => $min, 'max' => $max];

		if(Collect::model()->getPropertyType($property) === 'decimal') {
			$attributes['step'] = (string)(1 / pow(10, Collect::model()->getPropertyDecimal($property)));
		}

		return $attributes;

	}

	public static function p(string $property): \PropertyDescriber {

		$d = Collect::model()->describer($property, [
			'name' => s("Nom de la collecte"),
			'description' => s("Description"),
			'endsAt' => s("Fin de la collecte"),
			'word' => s("Mot joint au relevé"),
			'minimum' => s("Nombre de fermes requis pour publier un prix"),
			'trimLow' => s("Prix écartés du calcul"),
			'ratioHigh' => s("Prix très éloignés de la moyenne"),
			'outside' => s("Fermes de la mercuriale générale"),
			'organic' => s("Mode de production"),
		]);

		switch($property) {

			case 'name' :
				$d->placeholder = s("Relevé de printemps");
				break;

			case 'description' :
				$d->field = 'textarea';
				$d->after = \util\FormUi::info(s("Ce texte remplace le mot d'accueil du réseau sur le formulaire de saisie des prix."));
				break;

			case 'endsAt' :
				$d->attributes = ['min' => date('Y-m-d', \Clock::shift('+ 1 day'))];
				break;

			case 'word' :
				$d->field = 'textarea';
				$d->attributes['rows'] = 5;
				$d->after = \util\FormUi::info(s("Ce texte est affiché en haut du relevé en PDF et du message envoyé aux fermes."));
				break;

			case 'minimum' :
				$d->attributes = self::getNumberRange('minimum');
				$d->unit = s("fermes");
				break;

			// Les deux parts dans un seul groupe, nommé pour les deux : un refus sur l'une ou l'autre
			// se pose sur son champ, `data-wrapper` se lisant en liste. Les bornes se lisent avant la
			// fermeture, que `dynamicField()` rebase sur `PropertyDescriber`.
			case 'trimLow' :

				$d->wrapper = 'trimLow trimHigh';

				$rangeLow = self::getNumberRange('trimLow');
				$rangeHigh = self::getNumberRange('trimHigh');

				$d->field = fn(\util\FormUi $form, Collect $e) =>
					'<div class="flex-align-center flex-wrap">'.
						$form->inputGroup(
							$form->number('trimLow', $e['trimLow'], $rangeLow).
							$form->unit(s("% en bas"))
						).
						$form->inputGroup(
							$form->number('trimHigh', $e['trimHigh'], $rangeHigh).
							$form->unit(s("% en haut"))
						).
					'</div>';

				break;

			case 'ratioHigh' :

				$d->wrapper = 'ratioHigh ratioLow';

				$rangeHigh = self::getNumberRange('ratioHigh');
				$rangeLow = self::getNumberRange('ratioLow');

				$d->field = fn(\util\FormUi $form, Collect $e) => CommunityUi::getRatioField($form, 'ratioHigh', $e['ratioHigh'], $rangeHigh, 'ratioLow', $e['ratioLow'], $rangeLow);

				break;

			case 'outside' :
				$d->field = 'yesNo';
				break;

			case 'organic' :
				$d->field = 'radio';
				$d->values = [
					Collect::ALL => s("Tous"),
					Collect::YES => s("Agriculture biologique seulement"),
				];
				$d->attributes = ['required' => TRUE];
				break;

		}

		return $d;

	}

}
?>
