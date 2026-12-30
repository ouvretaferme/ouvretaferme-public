<?php
namespace quotation;

/**
 * Le tableau des cotations arrêtées.
 *
 * Une méthode par cellule, chacune rendant sa cellule complète : avec sept
 * colonnes et quatre conditions (publiée, hors saison, contributeur, avec ou
 * sans fourchette), une méthode par ligne deviendrait une
 * forêt de conditions autour de fragments de balisage, et c'est là qu'on casse
 * une fermeture. Un état vide se réduit ici à une cellule vide.
 */
class TableUi {

	const POSITION_SCALE = 0.40;

	public function __construct() {
		\Asset::css('quotation', 'quotation.css');
		\Asset::js('quotation', 'quotation.js');
	}

	/**
	 * Un tableau par filière, dans l'ordre du référentiel.
	 *
	 * Au téléphone, chaque rang porte un seul prix, celui de la zone que la tête nomme et laisse choisir parmi
	 * `$regionsPublished`. `$regionUnpublished` est la région demandée quand elle ne publie aucun prix : la liste se lit
	 * alors sur le pays, et la tête le dit.
	 */
	public function getTable(\structure\Structure $eStructure, \Collection $cQuotation, \Collection $cSectorAll, array $filters, \Search $search, bool $contributor, ?int $norm, array $regionsPublished, ?string $regionUnpublished): string {

		if($cQuotation->empty()) {
			return '<div class="util-empty">'.s("Aucune cotation ne correspond à cette recherche.").'</div>';
		}

		$h = ($contributor === FALSE) ? new PanelUi()->getUnlock($eStructure) : '';

		$h .= $this->getConfidenceNotice($norm);

		$channel = ($filters['type'] === Reference::PRO) ? 'Pro' : 'Private';

		$head = $this->getCompareHead($eStructure, $filters, $contributor, $regionsPublished, $regionUnpublished);
		$head .= $this->getHead($eStructure, $filters, $search);

		foreach($cSectorAll as $eSector) {

			$cSector = $cQuotation->find(fn(Quotation $eQuotation) => $eQuotation['sector']->is($eSector));

			if($cSector->empty()) {
				continue;
			}

			$h .= $this->getSector($eStructure, $cSector, $eSector, $filters, $head, $channel, $contributor, $norm);

		}

		return $h;

	}

	private function getSector(\structure\Structure $eStructure, \Collection $cQuotation, Sector $eSector, array $filters, string $head, string $channel, bool $contributor, ?int $norm): string {

		$sector = $eSector['id'];

		// Hors saison d'un côté, le reste de l'autre : les premières se replient en bas
		// du tableau, lues au relevé de leur dernier prix, sans variation.
		$cQuotationSeason = $cQuotation->find(fn(Quotation $eQuotation) => $eQuotation['offSeason'] === FALSE);
		$cQuotationOffSeason = $cQuotation->find(fn(Quotation $eQuotation) => $eQuotation['offSeason']);

		$published = 0;

		foreach($cQuotationSeason as $eQuotation) {
			$published += (int)($eQuotation['result'.$channel] !== NULL);
		}

		// Une recherche déplie tout : elle a déjà retranché la liste, et laisser une
		// cotation trouvée derrière un repli ferait mentir le compte affiché — « 12
		// sur 146 » au-dessus d'un tableau qui en montre onze.
		$open = (($filters['search'] ?? '') !== '' or in_array($sector, $filters['open'], TRUE));

		$h = '<div class="quotation-sector">';

			// Le compte des publiées est accolé au titre : il parle de cette filière-là,
			// et il annonce la hauteur du tableau qui suit. Il compte les prix du pays, et
			// ne se montre pas là où la liste se lit sur une seule zone.
			$h .= '<div class="quotation-sector-head">';
				$h .= '<h2>'.SectorUi::getLabel($eSector).' '.\main\DesignUi::getCounter($published, class: 'hide-md-down').'</h2>';
			$h .= '</div>';

			// Au bureau, le `<table>` garde les pistes d'une `util-table` (quotation.css). Sous
			// 992px, où ses colonnes ne tiennent pas, il devient une liste comparée.
			$h .= '<table class="util-table util-table-plain util-table-stack util-table-stack-md-down util-list-cards util-table-compare'.($contributor ? ' util-table-compare-open' : '').' quotation-table'.$this->getVariant($filters).($open ? '' : ' is-folded').'">';

				$h .= '<thead class="util-table-sticky">'.$head.'</thead>';

				// Au téléphone, les produits sans prix dans la zone lue ferment la liste, sous un
				// titre posé dans le tbody du premier d'entre eux.
				$missing = $cQuotationSeason->find(fn(Quotation $eQuotation) => $eQuotation['reference'] === NULL)->count();
				$title = $this->getMissingTitle($missing);

				$position = 0;

				foreach($cQuotationSeason as $eQuotation) {

					$isMissing = ($eQuotation['reference'] === NULL);

					$h .= '<tbody'.$this->getPlace($position++, $isMissing ? 1 : 0).'>';

						if($isMissing) {
							$h .= $title;
							$title = '';
						}

						$h .= $this->getRow($eStructure, $eQuotation, $filters, $channel, $contributor, $norm, FALSE);

					$h .= '</tbody>';

				}

				if($cQuotationOffSeason->notEmpty()) {

					$rank = ($missing > 0) ? 2 : 0;

					$h .= '<tbody'.$this->getPlace(0, $rank).'>'.$this->getFold($cQuotationOffSeason->count(), $sector).'</tbody>';

					foreach($cQuotationOffSeason as $eQuotation) {
						$h .= '<tbody'.$this->getPlace($position++, $rank).'>'.$this->getRow($eStructure, $eQuotation, $filters, $channel, $contributor, $norm, TRUE).'</tbody>';
					}

				}

			$h .= '</table>';

		$h .= '</div>';

		return $h;

	}

	/**
	 * Le style du tbody d'un produit : sa place au téléphone (`--util-table-compare-rank`), et la
	 * bande de son rang au bureau. Les bandes se comptent parmi les rangs d'un même tbody, dont
	 * chacun est ici le premier : un rang sur deux prend donc celle des rangs pairs. `tbody-even`
	 * ne la donnerait qu'aux cellules, quand le rang d'une `util-table` peint son propre fond.
	 */
	private function getPlace(int $position, int $rank): string {

		$style = [];

		if($rank > 0) {
			$style[] = '--util-table-compare-rank: '.$rank;
		}

		if($position % 2 === 1) {
			$style[] = '--background-odd: var(--background-even)';
		}

		return ($style === []) ? '' : ' style="'.implode('; ', $style).'"';

	}

	/**
	 * Le titre des produits de saison sans prix dans la zone lue, que le bureau ne montre pas : la
	 * raison, la même pour tous, s'y lit une fois et non à chaque rang.
	 */
	private function getMissingTitle(int $missing): string {

		if($missing === 0) {
			return '';
		}

		$h = '<tr class="tr-title util-table-stack-card-only">';
			$h .= '<td>';
				$h .= p("{value} produit sans prix", "{value} produits sans prix", $missing);
				$h .= '<div class="util-annotation">'.s("Pas assez de producteurs").'</div>';
			$h .= '</td>';
		$h .= '</tr>';

		return $h;

	}

	/**
	 * Le contenu de la cellule du nom, précédé de la vignette de l'espèce. Chaque ligne porte la sienne, en tête de
	 * la grille et dans les tableaux qui rendent les mêmes cotations (onglet Cotations d'un réseau, saisie des prix,
	 * contribution publique, mercuriale publiée, tableaux des régions) : le même objet visuel partout, dupliqué, une
	 * copie suivrait la prochaine évolution et les autres non. Une cotation sans espèce garde la place de l'image
	 * vide (`getVignetteBlank()`) : tous les noms de la grille partent du même bord. `$tag` est la balise qui
	 * enveloppe la vignette et le contenu, `span` dans une cellule qui n'admet pas de bloc.
	 */
	public static function getVignette(Quotation $eQuotation, string $content, string $tag = 'div'): string {

		$image = $eQuotation['plant']->notEmpty() ? \plant\PlantUi::getVignette($eQuotation['plant'], '1.5rem') : self::getVignetteBlank($tag);

		return \main\DesignUi::getVignette($tag, $image, '<'.$tag.' class="quotation-table-subject">'.$content.'</'.$tag.'>');

	}

	/**
	 * La place d'une vignette, vide, pour un nom qui n'a pas d'image.
	 */
	private static function getVignetteBlank(string $tag): string {
		return '<'.$tag.' class="quotation-table-blank"></'.$tag.'>';
	}

	/**
	 * La zone d'une colonne, sous sa forme courte.
	 *
	 * L'en-tête est en capitales sur des pistes fixes : un nom entier s'y empile sur plusieurs
	 * lignes dès une vingtaine de signes. Le titre du groupe et la liste du déroulant de région
	 * nomment la zone en entier.
	 *
	 * ⚠️ La zone d'un groupe **est son identifiant** : elle se reconnaît à la structure de
	 * l'écran et non à `QuotationSetting::getLevel()`, qui prend un identifiant court pour
	 * un département.
	 */
	private function getAreaLabel(\structure\Structure $eStructure, ?string $area): string {

		if($area === NULL) {
			return '';
		}

		return ((string)$eStructure['id'] === $area)
			? s("Réseau")
			: QuotationSetting::getAreaShortName($area);

	}

	/**
	 * La zone à laquelle la liste se compare : la région quand elle est choisie, le pays sinon.
	 */
	private function getComparedArea(array $filters): ?string {

		$region = $filters['region'] ?? NULL;

		return (($filters['level'] ?? NULL) === \structure\Member::REGION and $region !== NULL) ? $region : $filters['area'];

	}

	private function getTaxes(array $filters): string {
		return ($filters['type'] === Reference::PRO) ? s("HT") : s("TTC");
	}

	/**
	 * La tête du téléphone : la zone du prix de chaque rang, et ce que la seconde rangée porte dessous.
	 */
	private function getCompareHead(\structure\Structure $eStructure, array $filters, bool $contributor, array $regionsPublished, ?string $regionUnpublished): string {

		$detail = ($regionUnpublished === NULL) ? '' : s("Aucun prix dans la région {area}", ['area' => encode(QuotationSetting::getAreaName($regionUnpublished))]);

		if($filters['mine'] ?? FALSE) {
			$below = s("Votre écart · Votre prix");
		} else if($contributor) {
			$below = s("Votre écart");
		} else {
			$below = '';
		}

		return \main\DesignUi::getCompareHead(s("Produit"), $this->getAreaChoice($eStructure, $filters, $regionsPublished), $detail, $below);

	}

	/**
	 * Le nom de la zone lue, qui ouvre le choix de la zone à laquelle toute la liste se compare. Une région
	 * qui ne publie rien n'y est pas : la choisir ramènerait au pays.
	 */
	private function getAreaChoice(\structure\Structure $eStructure, array $filters, array $regionsPublished): string {

		$areaCompared = $this->getComparedArea($filters);
		$label = encode(QuotationSetting::getAreaName($areaCompared)).' '.$this->getTaxes($filters);

		if($regionsPublished === []) {
			return $label;
		}

		$getItem = fn(string $area, string $name, array $changes) => '<a '.attr('href', ResultUi::url($eStructure, $filters, $changes)).' class="dropdown-item'.(($area === $areaCompared) ? ' selected' : '').'">'.$name.'</a>';

		$h = '<a data-dropdown="bottom-end" class="dropdown-toggle">'.$label.'</a>';

		$h .= '<div class="dropdown-list">';

			$h .= '<div class="dropdown-title">'.s("Me comparer à").'</div>';
			$h .= $getItem($filters['area'], encode(QuotationSetting::getAreaName($filters['area'])), ['level' => \structure\Member::COUNTRY]);

			foreach(QuotationSetting::getRegions() as $code => $name) {

				if(in_array($code, $regionsPublished, TRUE)) {
					$h .= $getItem($code, $name, ['level' => \structure\Member::REGION, 'region' => $code]);
				}

			}

		$h .= '</div>';

		return $h;

	}

	private function getHead(\structure\Structure $eStructure, array $filters, \Search $search): string {

		$locked = ($filters['contributor'] ?? TRUE) ? '' : ' is-muted';

		$h = '<tr class="util-table-head">';

			// Deux colonnes de prix, jamais interchangeables : celle du pays porte le tri
			// — c'est la médiane de référence —, celle de la région se lit à côté. La zone
			// nomme la colonne, l'assiette la précise sur une seconde ligne : mise à la
			// suite, elle se lisait comme une partie du nom de la région.
			$taxesLine = '<div class="quotation-table-taxes">'.s("Prix {value}", $this->getTaxes($filters)).'</div>';

			$h .= '<th class="quotation-table-plant">'.$search->linkSort('name', s("Produit")).'</th>';

			if($filters['mine'] ?? FALSE) {
				$h .= '<th class="quotation-table-own text-end">'.s("Moi").$taxesLine.'</th>';
			}

			// Sans tri : les deux colonnes de prix se lisent l'une contre l'autre, dans
			// l'ordre du référentiel qui groupe les déclinaisons d'une même espèce. Trier
			// par prix cassait ce groupement pour classer des choux avec des tomates.
			$h .= '<th class="quotation-table-price text-end">'.$this->getAreaLabel($eStructure, $filters['area']).$taxesLine.'</th>';

			if(($filters['region'] ?? NULL) !== NULL) {
				$h .= '<th class="quotation-table-region text-end">'.$this->getRegionChoice($eStructure, $filters).$taxesLine.'</th>';
			}
			// La variation compare deux arrêtés : tant qu'il n'y a pas assez de
			// profondeur d'historique pour qu'elle veuille dire quelque chose, la
			// colonne reste éteinte plutôt que d'afficher un « nouveau » partout.
			if(FEATURE_QUOTATION_VARIATION !== FALSE) {
				$h .= '<th class="quotation-table-evolution text-end">'.$search->linkSort('evolution', s("Variation")).'</th>';
			}

			// Les trois colonnes se rapportent à la base choisie plus haut, et rien ne le
			// disait : sur « Auvergne », une position et un écart sans zone se lisaient
			// comme nationaux, à côté de deux colonnes de prix qui nomment la leur.
			$baseLine = '<div class="quotation-table-taxes">'.$this->getAreaLabel($eStructure, $this->getComparedArea($filters)).'</div>';

			$h .= '<th class="quotation-table-position text-end'.$locked.'">'.s("Votre position").$baseLine.'</th>';
			$sortDeviation = ($filters['contributor'] ?? TRUE) ? $search->linkSort('deviation', s("Votre écart")) : s("Votre écart");

			$h .= '<th class="quotation-table-deviation text-end'.$locked.'">'.$sortDeviation.$baseLine.'</th>';
			$h .= '<th class="quotation-table-structures text-end">'.$search->linkSort('structures', s("Producteurs")).$baseLine.'</th>';

		$h .= '</tr>';

		return $h;

	}

	/**
	 * La bascule des hors-saison.
	 *
	 * Les lignes sont toujours rendues et la bascule se fait sans requête : une
	 * navigation remontait l'écran en haut de page, loin du repli qu'on venait
	 * d'ouvrir. L'état reste dans l'URL (`QuotationFold`), pour qu'un lien partagé
	 * ou une page rechargée montre ce qu'on regardait.
	 */
	private function getFold(int $total, int $sector): string {

		$h = '<tr class="util-table-row">';
			$h .= '<td class="util-table-full quotation-table-fold">';
				$h .= '<button type="button" class="btn btn-sm btn-outline-primary quotation-fold" data-sector="'.$sector.'">';
					$h .= '<span class="quotation-fold-chevron">'.\Asset::icon('chevron-right').'</span> ';
					$h .= p("{value} prix hors saison", "{value} prix hors saison", $total);
				$h .= '</button>';
			$h .= '</td>';
		$h .= '</tr>';

		return $h;

	}

	/**
	 * La variante de grille, d'après les deux colonnes optionnelles.
	 *
	 * Les largeurs restent dans la feuille de style : quatre combinaisons, quatre
	 * `grid-template-columns`. Les composer en PHP aurait mis les mesures de la
	 * mise en page dans le rendu, où personne ne va les chercher.
	 */
	private function getVariant(array $filters): string {

		return (FEATURE_QUOTATION_VARIATION ? ' is-evolution' : '').
			(($filters['region'] ?? NULL) === NULL ? '' : ' is-region').
			(($filters['mine'] ?? FALSE) ? ' is-own' : '');

	}

	/**
	 * Une ligne. En mode replié, les chiffres sont ceux du dernier arrêté connu.
	 */
	private function getRow(\structure\Structure $eStructure, Quotation $eQuotation, array $filters, string $channel, bool $contributor, ?int $norm, bool $stale): string {

		$result = $stale ? ($eQuotation['last'] ?? NULL) : $eQuotation['result'.$channel];

		$h = '<tr class="util-table-row quotation-table-row'.($result === NULL ? ' is-empty' : '').($stale ? ' is-stale' : '').'">';

			$h .= $this->getNameCell($eStructure, $eQuotation, $filters, $result, $stale, $contributor);

			if($result === NULL) {

				// De la deuxième piste jusqu'au bout : le pendant du `colspan`, sans avoir
				// à recompter les colonnes optionnelles. Pas de cellule de producteurs —
				// il n'y en a pas assez pour publier, c'est ce que la phrase dit déjà, et
				// un tiret de plus derrière elle ne fait que répéter l'absence.
				$h .= '<td class="quotation-table-reason util-table-stack-table-only">'.$this->getReason($eQuotation).'</td>';

			} else {
				$h .= $this->getColumnCells($eStructure, $eQuotation, $filters, $result, $channel, $contributor, $norm, $stale);
			}

			$h .= $this->getCompareCells($eStructure, $eQuotation, $filters, $result, $channel, $contributor);

		$h .= '</tr>';

		return $h;

	}

	/**
	 * Les colonnes du bureau après le nom, que le téléphone ne montre pas.
	 */
	private function getColumnCells(\structure\Structure $eStructure, Quotation $eQuotation, array $filters, array $result, string $channel, bool $contributor, ?int $norm, bool $stale): string {

		$h = '';

		if($filters['mine'] ?? FALSE) {
			$h .= $this->getOwnCell($eQuotation, $channel);
		}

		$h .= $this->getPriceCell($eStructure, $eQuotation, $result, $norm, $filters, $contributor);

		if(($filters['region'] ?? NULL) !== NULL) {
			$h .= $this->getRegionCell($eStructure, $eQuotation, $channel, $filters, $norm, $contributor);
		}

		// Les cellules qui suivent la région sont les dernières de la ligne : les taire
		// laisse leurs colonnes vides sans décaler les autres.
		if($stale and $this->isStaleSilent($eQuotation, $contributor)) {
			return $h;
		}

		if(FEATURE_QUOTATION_VARIATION !== FALSE) {
			$h .= $this->getEvolutionCell($eQuotation, $channel, $stale);
		}

		$h .= $this->getPositionCell($eQuotation, $contributor);
		$h .= $this->getDeviationCell($eQuotation, $contributor);
		$h .= $this->getStructuresCell($eQuotation);

		return $h;

	}

	/**
	 * Les cellules du téléphone après le nom : le prix de la zone que la tête nomme, l'écart à ce prix,
	 * et le chevron qui ouvre la fiche sur cette zone. Un prix que la région ne publie pas manque, celui
	 * du pays ne prend pas sa place.
	 */
	private function getCompareCells(\structure\Structure $eStructure, Quotation $eQuotation, array $filters, ?array $result, string $channel, bool $contributor): string {

		$reference = $eQuotation['reference'];

		$h = '';

		if($reference !== NULL) {
			$h .= '<td class="util-table-stack-action util-table-stack-action-text util-table-stack-card-only">'.\util\TextUi::money($reference['price'], precision: 2).'</td>';
		}

		$below = [];

		if($eQuotation['deviation'] !== NULL) {
			$below[] = $this->getDeviationChip($eQuotation['deviation']);
		}

		// Le prix que la structure a donné se lit même quand la zone n'en publie pas.
		if(($filters['mine'] ?? FALSE) and $eQuotation['own'.$channel] !== NULL) {
			$below[] = '<span class="color-text">'.\util\TextUi::money($eQuotation['own'.$channel], precision: 2).'</span>';
		}

		if($below !== []) {
			// Une phrase entière : un écart enfant direct de la cellule partirait dans sa colonne (component.css)
			$h .= '<td class="util-table-compare-before util-table-stack-card-only"><span>'.implode(' · ', $below).'</span></td>';
		}

		if($result !== NULL and $contributor) {
			$area = ($reference === NULL) ? $filters['area'] : $this->getComparedArea($filters);
			$h .= \main\DesignUi::getCompareOpen(ResultUi::url($eStructure, $filters, ['quotation' => $eQuotation['id'], 'area' => $area]));
		}

		return $h;

	}

	/**
	 * Une ligne hors saison dont la variation, la position, l'écart et les producteurs ne
	 * rendraient chacun qu'un tiret. La variation n'en rend jamais d'autre hors saison, et
	 * les trois autres suivent les conditions de leur cellule. La réserve
	 * d'un lecteur qui ne contribue pas reste affichée : elle dit ce qu'il gagnerait.
	 */
	private function isStaleSilent(Quotation $eQuotation, bool $contributor): bool {

		if($contributor === FALSE) {
			return FALSE;
		}

		return (
			($eQuotation['deviation'] ?? NULL) === NULL and
			($eQuotation['reference']['n'] ?? NULL) === NULL
		);

	}

	private function getNameCell(\structure\Structure $eStructure, Quotation $eQuotation, array $filters, ?array $result, bool $stale, bool $contributor): string {

		// Même forme que sur l'écran de saisie : le nom et son unité sur une ligne,
		// l'unité en gris.
		$name = encode($eQuotation['name']);
		$reference = $eQuotation['reference'];

		// Le nom porte déjà l'espèce — « Betterave botte », « Tomate cerise » —
		// contrairement à la maquette qui séparait l'espèce de sa déclinaison.
		// L'afficher deux fois donnait « Ail Ail ».
		// Le détail d'une cotation — l'historique, les zones, la fourchette — fait
		// partie de ce que la réciprocité rend : qui ne transmet pas ses prix lit la
		// médiane, pas ce qu'il y a derrière. Le nom reste affiché, il cesse
		// seulement d'être une porte.
		$subject = ($result === NULL or $contributor === FALSE) ?
			'<span>'.$name.'</span>' :
			'<a href="'.ResultUi::url($eStructure, $filters, ['quotation' => $eQuotation['id']]).'" class="util-table-row-name">'.$name.'</a>';

		$subject .= ' <span class="quotation-table-unit">'.s("par {unit}", ['unit' => encode($eQuotation['unit']['singular'])]).'</span>';

		// Au téléphone, sous le nom : les producteurs de la zone lue. Un produit de saison sans
		// prix n'a que son nom, la raison est dans le titre de son groupe.
		if($reference !== NULL) {
			$detail = p("{value} producteur", "{value} producteurs", $reference['n']);
		} else if($stale) {
			$detail = $this->getReason($eQuotation);
		} else {
			$detail = '';
		}

		$h = '<td class="quotation-table-plant">';

			$cell = '<div class="quotation-table-name">'.\main\DesignUi::getCompareSubject($subject, $detail).'</div>';

			// Hors saison, la date du dernier prix passe sous le nom plutôt qu'à la place de
			// l'unité : deux cotations du même nom ne se distinguent que par elle
			// (« Concombre par kg », « Concombre par pièce »). Elle date le prix du pays : au
			// téléphone, elle ne date rien quand la région lue n'en a pas.
			if($stale and $result !== NULL) {
				$cell .= '<div class="util-annotation'.($reference === NULL ? ' util-table-stack-table-only' : '').'">'.s("dernier prix le {date}", ['date' => \util\DateUi::numeric($result['date'])]).'</div>';
			}

			$h .= self::getVignette($eQuotation, $cell);

		$h .= '</td>';

		return $h;

	}

	private function getPriceCell(\structure\Structure $eStructure, Quotation $eQuotation, array $result, ?int $norm, array $filters, bool $contributor): string {

		$confidence = QuotationSetting::getConfidenceLevel($result['confidence'] ?? NULL);

		$h = '<td class="quotation-table-price util-table-stack-table-only text-end">';

			$h .= $this->getPriceLink($eStructure, $eQuotation, $filters, $filters['area'], $result['price'], $contributor);

			// La norme ne se signale pas : seuls les écarts portent une marque. Un
			// signal constant sur tout l'écran devient un ornement qu'on apprend à
			// ignorer, ici puis ailleurs.
			if($confidence !== NULL and ($norm === NULL or $confidence !== $norm)) {
				$h .= $this->getConfidenceMark($confidence);
			}

		$h .= '</td>';

		return $h;

	}

	/**
	 * Le prix de la région, quand elle en publie un.
	 *
	 * Vide plutôt qu'un repli sur le prix national : une région sous le seuil de
	 * publication n'a pas de prix, et recopier celui du pays ferait croire à une
	 * mesure locale qui n'existe pas.
	 */
	private function getRegionCell(\structure\Structure $eStructure, Quotation $eQuotation, string $channel, array $filters, ?int $norm, bool $contributor): string {

		$result = $eQuotation['resultRegion'.$channel] ?? NULL;

		$h = '<td class="quotation-table-region util-table-stack-table-only text-end">';

			if($result === NULL) {

				$h .= \util\TextUi::none();

			} else {

				$h .= $this->getPriceLink($eStructure, $eQuotation, $filters, $filters['region'], $result['price'], $contributor);

				// La fiabilité se marque ici comme sur le prix national, et pour une raison
				// plus forte : une région réunit moins de fermes qu'un pays, c'est donc la
				// colonne où l'indice a le plus de chances de s'écarter de la norme.
				$confidence = QuotationSetting::getConfidenceLevel($result['confidence'] ?? NULL);

				if($confidence !== NULL and ($norm === NULL or $confidence !== $norm)) {
					$h .= $this->getConfidenceMark($confidence);
				}

			}

		$h .= '</td>';

		return $h;

	}

	/**
	 * Le nom de la région, en déroulant.
	 *
	 * La colonne s'ouvre sur la région de la ferme, mais la comparaison ne s'arrête
	 * pas à ses frontières : qui livre à cheval sur deux régions, ou se demande ce
	 * qui se pratique à côté, change de région sans quitter l'écran.
	 *
	 * Le déroulant est celui du framework : `data-dropdown` sur le déclencheur, la
	 * `.dropdown-list` en frère immédiat — `Lime.Dropdown.getListFromButton()` la
	 * cherche en `nextElementSibling`.
	 */
	private function getRegionChoice(\structure\Structure $eStructure, array $filters): string {

		$h = '<a class="quotation-table-region-choice" data-dropdown="bottom-end">'.QuotationSetting::getAreaShortName($filters['region']).'</a>';

		$h .= '<div class="dropdown-list">';

			$h .= '<div class="dropdown-title">'.s("Région").'</div>';

			foreach(QuotationSetting::getRegions() as $code => $name) {

				$url = ResultUi::url($eStructure, $filters, ['region' => $code]);

				$h .= '<a href="'.$url.'" class="dropdown-item'.(($filters['region'] === $code) ? ' selected' : '').'">'.$name.'</a>';

			}

		$h .= '</div>';

		return $h;

	}

	/**
	 * Le prix, en lien vers la fiche de la cotation sur la zone qui l'a produit.
	 *
	 * Chaque colonne mène à sa propre zone : cliquer sur le prix régional ouvre la
	 * fiche réglée sur la région, pas sur le pays. C'est la seule façon de ne pas
	 * perdre en chemin ce qu'on venait de regarder.
	 *
	 * Sans lien pour qui ne transmet pas ses prix : la fiche fait partie de ce que la
	 * réciprocité rend, et un lien qui mène à une page qui refuse est pire que pas de
	 * lien.
	 */
	private function getPriceLink(\structure\Structure $eStructure, Quotation $eQuotation, array $filters, ?string $area, float $price, bool $contributor): string {

		$money = \util\TextUi::money($price, precision: 2);

		if($contributor === FALSE or $area === NULL) {
			return '<b>'.$money.'</b>';
		}

		$url = ResultUi::url($eStructure, $filters, ['quotation' => $eQuotation['id'], 'area' => $area]);

		return '<a href="'.$url.'" class="quotation-table-link"><b>'.$money.'</b></a>';

	}

	private function getEvolutionCell(Quotation $eQuotation, string $channel, bool $stale): string {

		$value = $stale ? \util\TextUi::none() : $this->getChip($eQuotation['evolution'.$channel]);

		return '<td class="quotation-table-evolution util-table-stack-table-only text-end">'.$value.'</td>';

	}

	/**
	 * La jauge : le repère central est la référence, le point est le lecteur.
	 *
	 * Sans contribution il ne reste que la piste vide. Ce qu'on réserve doit être
	 * absent et non atténué — une position grisée resterait lisible.
	 *
	 * L'échelle est bornée à POSITION_SCALE : au-delà le point bute sur le bord, et
	 * c'est assumé — passé un certain écart, c'est le chiffre qu'il faut lire, pas
	 * la barre.
	 *
	 * `$stack` sert le tableau d'une collecte, qui passe en rangs au téléphone
	 * (`util-table-stack-compact`) : la tête de la liste nomme la cellule, qui ne porte
	 * son nom que pour la tablette (`data-head`), et celle qui n'a rien à montrer,
	 * réserve ou tiret, n'y occupe pas de rangée. Au bureau, la colonne la garde pour
	 * rester alignée. Sans `$stack`, c'est la cellule de la liste des prix du moment, que le
	 * téléphone lit par `getCompareCells()`.
	 */
	public function getPositionCell(Quotation $eQuotation, bool $contributor, bool $stack = FALSE): string {

		$deviation = $eQuotation['deviation'] ?? NULL;

		// La réserve d'abord, et les deux branches séparées : elles disaient la même
		// chose alors qu'elles ne parlent pas de la même absence. Le tiret veut dire
		// « rien à comparer sur cette ligne » — mesuré au 22/08, 37 des 85 cotations
		// publiées sont dans ce cas pour une structure qui en déclare 48. Leur servir
		// la trame de déverrouillage ferait un reproche à qui contribue déjà.
		if($contributor === FALSE) {
			return $this->getReaderCell('quotation-table-position', s("Votre position"), new PanelUi()->getVeil(), $stack, TRUE);
		}

		if($deviation === NULL) {
			return $this->getReaderCell('quotation-table-position', s("Votre position"), \util\TextUi::none(), $stack, TRUE);
		}

		$place = max(0, min(100, 50 + $deviation / self::POSITION_SCALE * 50));

		$direction = ($deviation > 0) ? ' is-above' : ' is-below';

		$h = '<div class="quotation-position">';

			$h .= '<div class="quotation-position-track">';

				$h .= '<div class="quotation-position-gap'.$direction.'" style="left: '.round(min(50, $place), 1).'%; width: '.round(abs($place - 50), 1).'%"></div>';
				$h .= '<div class="quotation-position-reference" style="left: 50%"></div>';
				$h .= '<div class="quotation-position-own'.$direction.'" style="left: '.round($place, 1).'%"></div>';

			$h .= '</div>';

		$h .= '</div>';

		return $this->getReaderCell('quotation-table-position', s("Votre position"), $h, $stack, FALSE);

	}

	private function getStructuresCell(Quotation $eQuotation): string {

		$value = ($eQuotation['reference'] === NULL) ? \util\TextUi::none() : $eQuotation['reference']['n'];

		// La dernière colonne du bureau, que les cellules du téléphone suivent dans le balisage.
		return '<td class="quotation-table-structures util-table-edge-end util-table-stack-table-only text-end">'.$value.'</td>';

	}

	private function getOwnCell(Quotation $eQuotation, string $channel): string {

		$own = $eQuotation['own'.$channel] ?? NULL;

		$value = ($own === NULL)
			? \util\TextUi::none()
			: '<span class="quotation-table-own-price">'.\util\TextUi::money($own, precision: 2).'</span>';

		return '<td class="quotation-table-own util-table-stack-table-only text-end">'.$value.'</td>';

	}

	public function getDeviationCell(Quotation $eQuotation, bool $contributor, bool $stack = FALSE): string {

		$deviation = $eQuotation['deviation'] ?? NULL;

		if($contributor === FALSE) {
			return $this->getReaderCell('quotation-table-deviation', s("Votre écart"), new PanelUi()->getVeil(), $stack, TRUE);
		}

		if($deviation === NULL) {
			return $this->getReaderCell('quotation-table-deviation', s("Votre écart"), \util\TextUi::none(), $stack, TRUE);
		}

		return $this->getReaderCell('quotation-table-deviation', s("Votre écart"), $this->getDeviationChip($deviation), $stack, FALSE);

	}

	private function getDeviationChip(float $deviation): string {
		return $this->getChip($deviation * 100, s("= référence"));
	}

	/**
	 * Une cellule de la position ou de l'écart du lecteur, voir `getPositionCell()` pour `$stack`.
	 * `$placeholder` dit que la valeur tient la place d'une donnée que le lecteur n'a pas :
	 * la trame d'une position réservée, ou le tiret faute de prix à comparer.
	 */
	private function getReaderCell(string $class, string $label, string $value, bool $stack, bool $placeholder): string {

		if($stack) {
			return '<div class="'.$class.' text-end'.($placeholder ? ' hide-sm-down' : '').'" data-head="'.encode($label).'">'.$value.'</div>';
		}

		return '<td class="'.$class.' util-table-stack-table-only text-end">'.$value.'</td>';

	}

	/**
	 * Pourquoi une cotation n'est pas publiée.
	 *
	 * L'effectif exact n'est jamais dit : sur un département à deux maraîchers,
	 * « une structure déclare » désigne quelqu'un.
	 */
	private function getReason(Quotation $eQuotation): string {

		if($eQuotation['offSeason']) {
			return s("Hors saison, reprise en {month}", ['month' => $this->getNextMonth($eQuotation)]);
		}

		return s("Pas assez de producteurs pour publier un prix");

	}

	/**
	 * Le mois de reprise est le prochain de la saison, pas le premier de l'année
	 * civile : en août, un poireau reprend en octobre et non en janvier.
	 */
	private function getNextMonth(Quotation $eQuotation): string {

		$months = (array)$eQuotation['seasonMonths'];

		if($months === []) {
			return '—';
		}

		sort($months);

		$current = (int)\Clock::format('n');
		$next = NULL;

		foreach($months as $month) {

			if($month > $current) {
				$next = $month;
				break;
			}

		}

		return \util\DateUi::getMonthName($next ?? $months[0]);

	}

	/**
	 * La pastille de variation. Le pourcentage arrive **déjà en pourcents** — c'est
	 * ce que rend addEvolution() — et non en proportion.
	 */
	public function getChip(?float $percent, ?string $neutral = NULL): string {

		// quotation-chip ne porte aucune forme : la ligne d'un tableau qui ne se cote plus grise sa pastille par lui
		// (quotation.css), une feuille de package ne prenant pas util-variation pour sujet.
		$attributes = ['class' => 'quotation-chip'];

		// Un prix sans mois d'avant vient d'apparaître, ce que l'acheteur lit : « nouveau », sur le châssis nu.
		if($percent === NULL) {
			return \main\DesignUi::getVariation(s("nouveau"), attributes: $attributes);
		}

		// L'écart nul prend « = » sur le châssis nu, comme partout, ou le libellé qui nomme la référence
		if(abs($percent) < 0.5) {
			return \main\DesignUi::getVariation($neutral ?? '=', attributes: $attributes);
		}

		// Une évolution de prix n'est ni bonne ni mauvaise en soi : la baisse qui sert
		// l'acheteur dessert le vendeur. La teinte reste neutre, la flèche dit le sens.
		$tone = ($neutral !== NULL)
			? (($percent > 0) ? 'above' : 'below')
			: 'neutral';
		$arrow = ($percent > 0) ? '▲' : '▼';

		// La flèche porte déjà le signe : « ▼ -1 % » le dit deux fois.
		return \main\DesignUi::getVariation($arrow.' '.round(abs($percent)).' %', $tone, $attributes);

	}

	public function getConfidenceMark(int $level): string {

		$h = '<span class="util-confidence is-'.$level.'">';

			for($bar = 1; $bar <= 3; $bar++) {
				$h .= '<span'.(($bar <= $level) ? ' class="is-on"' : '').'></span>';
			}

		$h .= '</span>';

		return $h;

	}

	/**
	 * La mention qui nomme la norme quand elle est basse.
	 *
	 * Sans elle, l'absence de marque se lirait comme « faible » alors qu'elle dit
	 * « comme les autres » — et une marque isolée au milieu d'une zone annoncée
	 * comme maigre passerait pour une incohérence. Sous 992px, la liste n'a pas ces
	 * marques, et la phrase qui les annonce s'efface.
	 */
	private function getConfidenceNotice(?int $norm): string {

		if($norm !== 1) {
			return '';
		}

		$h = '<div class="util-block-info">';
			$h .= s("Peu de producteurs ont déclaré un prix sur ces critères, lisez ces prix comme un ordre de grandeur.");
			$h .= '<span class="hide-md-down"> '.s("Un indice de confiance est affiché pour les cotations les mieux renseignées.").'</span>';
		$h .= '</div>';

		return $h;

	}

}
?>
