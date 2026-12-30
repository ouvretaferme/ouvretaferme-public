<?php
namespace external;

class LineLib extends LineCrud {

	/**
	 * Ce qu'une ligne lit de son unité : le type et le fqn pour la compatibilité avec un produit
	 * (`MappingLib::isCompatible()`), les noms pour l'afficher.
	 */
	const UNIT_SELECTION = ['fqn', 'type', 'singular', 'plural', 'short'];

	/**
	 * Un prix unitaire lu plus de deux fois au-dessus ou en dessous de son prix habituel désigne une
	 * ligne mal lue : une quantité de travers (0,76 € le kg d'échalote pour 6 €), ou le montant de
	 * l'article voisin sous le numéro et le libellé d'un autre (14,00 € le kg de fenouil, le prix de la
	 * mâche). Mesuré sur les tickets d'une structure (décidé le 2026-12-17) : un ticket bien lu reste à
	 * 1,09 fois au plus du prix habituel de chaque article, un changement de prix de saison à 1,5 fois,
	 * quand chaque ticket décalé porte au moins une ligne à 2,4 fois.
	 */
	const PRICE_GAP_MAX = 2;

	/**
	 * Les rapports importés dont le prix habituel se tire, les plus récents.
	 */
	const PRICES_DOCUMENTS = 10;

	/**
	 * Un article n'a de prix habituel que sur au moins deux rapports importés : deux prix à moins de 10 %
	 * l'un de l'autre, ou, à partir de trois, plus de la moitié à moins de 10 % de leur médiane. Un prix
	 * libre, un comptage libre ou une pesée au prix saisi varient d'un ticket à l'autre, et rien ne dit
	 * alors qu'un prix lu est inhabituel. Deux rapports suffisent pour qu'une structure qui commence voie
	 * déjà une ligne décalée sur ses premiers tickets.
	 */
	const PRICES_MINIMUM = 2;

	const PRICES_SPREAD = 0.1;

	/**
	 * Les propriétés d'une ligne que l'écran de vérification construit : sa correction (c2) et son ajout
	 * (« Ajouter un article », R-08) par défaut, son produit (`product`) ou son passage en article sans
	 * produit (`free`) pour l'association (F1), ou sa seule TVA (`vat`, `updateVat()`).
	 */
	// `free` à la création seulement : l'article qui comble l'écart naît sans produit, comme ceux de la lecture
	public static function getPropertiesCreate(?string $origin = NULL): array {
		return ['label', 'number', 'quantity', 'unit', 'amountIncludingVat', 'vatAmount', 'free'];
	}

	public static function getPropertiesUpdate(?string $origin = NULL): array {

		return match($origin) {
			NULL => ['label', 'number', 'quantity', 'unit', 'amountIncludingVat', 'vatAmount'],
			'product' => ['product'],
			'free' => ['free'],
			'vat' => ['vatAmount'],
		};

	}

	public static function getByDocument(Document $eDocument): \Collection {
		return self::getByDocuments(new \Collection([$eDocument['id'] => $eDocument]))[$eDocument['id']];
	}

	/**
	 * La ligne telle que le contrôle du document la compte (`DocumentLib::getControl()`), relue comme
	 * l'écran la lit : sa TVA calculée au taux de son produit, ou du produit suggéré, quand elle ne
	 * l'imprime pas (`DocumentLib::getLinesVatProduct()`), et ce taux dans `rateProduct`. C'est la TVA
	 * que « Modifier la ligne » montre, et celle à laquelle `update()` compare la TVA postée. `eProductShown` est le
	 * produit que le même formulaire montre, celui de la ligne ou celui qu'on lui suggère. `gap` est
	 * l'écart à la base imprimée (`ReadLib::getOutOfBase()`), `outOfBase` dit de la ligne qu'elle en est hors, et
	 * `outOfBaseCandidate` qu'elle peut l'être sans que rien ne la désigne. `cLineDocument` sont les lignes lues.
	 * `vatShown` est la TVA que le formulaire montre : vide quand l'import l'attend, la ligne n'ayant aucun taux et la
	 * répartition que rejoue la correction ne lui en donnant pas, et vide aussi à la place de la part d'une ligne qui peut
	 * être hors de la base. Une TVA saisie s'y reconnaît ainsi toujours, qu'elle soit nulle ou égale à la part.
	 */
	public static function getControlled(\structure\Structure $eStructure, Document $eDocument, Line $e): Line {

		$cLineDocument = self::getByDocument($eDocument);
		$cLine = $cLineDocument->find(fn(Line $eLine) => $eLine->is($e));

		$suggestions = MappingLib::getSuggestions($eStructure, $cLine);

		$eLineControlled = DocumentLib::getLinesVatProduct($eStructure, $eDocument, $cLine, $suggestions)->first();

		$eLineControlled['eProductShown'] = $eLineControlled['product']->notEmpty() ?
			$eLineControlled['product'] :
			$suggestions[$eLineControlled['position']] ?? new \product\Product();

		$gap = ReadLib::getOutOfBaseByDocument($eDocument, $cLineDocument);

		$eLineControlled['cLineDocument'] = $cLineDocument;
		$eLineControlled['gap'] = $gap;
		$eLineControlled['outOfBase'] = in_array($eLineControlled['position'], $gap['keys'] ?? [], TRUE);
		$eLineControlled['outOfBaseCandidate'] = in_array($eLineControlled['position'], $gap['candidates'] ?? [], TRUE);

		$isVatAwaited = (
			$eStructure->hasVat() and
			DocumentLib::isVatUnprinted($eLineControlled) and
			$eLineControlled['rateProduct'] === NULL and
			self::shareVatPrinted($eDocument, ReadLib::getLinesPrinted($cLineDocument, $eDocument['taxes']))[$eLineControlled['position']]['rate'] === NULL
		);

		$isVatShared = ($eLineControlled['outOfBaseCandidate'] and $eLineControlled['vatDeduced']);

		$eLineControlled['vatShown'] = ($isVatAwaited or $isVatShared) ? NULL : $eLineControlled['vatAmount'];

		return $eLineControlled;

	}

	/**
	 * La ligne corrigée garde le produit qu'on lui suggérait avant la correction (`$eLineControlled`, `getControlled()`).
	 * Son libellé, son numéro et son unité sont ce dont la suggestion se tire (`MappingLib::getSuggestions()`) : que l'un
	 * d'eux change, et elle désignerait un autre produit que celui que la personne avait sous les yeux. Un produit qui ne
	 * se vend pas dans la nouvelle unité n'est pas gardé : l'association en serait refusée, et la recherche d'un autre
	 * suit l'unité déjà enregistrée.
	 */
	public static function isSuggestionKept(Line $e, Line $eLineControlled): bool {

		return (
			$eLineControlled['product']->empty() and
			$eLineControlled['eProductShown']->notEmpty() and
			(
				$e['label'] !== $eLineControlled['label'] or
				$e['number'] !== $eLineControlled['number'] or
				$e['unit']->is($eLineControlled['unit']) === FALSE
			) and
			$e->acceptProduct($eLineControlled['eProductShown'])
		);

	}

	/**
	 * Les lignes de chaque document, indexées par leur position, en une requête quel que soit le nombre
	 * de documents. Une ligne associée à un produit désactivé ou
	 * supprimé depuis se lit à associer (R-13, CL-34) : `product` vide, et le produit dans
	 * `eProductDisabled` pour que l'écran le nomme. Le produit reste en base sur la ligne, qui le
	 * retrouve s'il est réactivé avant l'import ; importée sans lui, la ligne ne touche pas à la
	 * correspondance (`MappingLib::saveByLines()`).
	 */
	public static function getByDocuments(\Collection $cDocument): \Collection {

		$cLine = Line::model()
			->select(Line::getSelection() + [
				'unit' => self::UNIT_SELECTION,
				'product' => ['name', 'variety', 'frozen', 'variants', 'status', 'profile', 'vignette', 'vat', 'organic', 'qualities', 'privatePrice', 'privatePriceInitial', 'privatePriceSteps', 'unit' => ['fqn', 'type', 'singular', 'short']],
			])
			->whereDocument('IN', $cDocument)
			->sort(['position' => SORT_ASC])
			->getCollection();

		$documents = [];
		$cLineByDocument = new \Collection();

		foreach($cDocument as $eDocument) {
			$documents[$eDocument['id']] = $eDocument;
			$cLineByDocument[$eDocument['id']] = new \Collection();
		}

		foreach($cLine as $eLine) {

			$eDocument = $documents[$eLine['document']['id']];

			$eLine['document'] = $eDocument;

			// Le produit des frais de livraison porte un statut spécial et non désactivé
			// (`MappingLib::applyProducts()`)
			if(
				$eLine['product']->notEmpty() and
				$eLine['product']['status'] !== \product\Product::ACTIVE and (
					$eLine->isShipping() === FALSE or
					$eLine->acceptProfile($eLine['product']) === FALSE
				)
			) {
				$eLine['eProductDisabled'] = $eLine['product'];
				$eLine['product'] = new \product\Product();
			} else {
				$eLine['eProductDisabled'] = new \product\Product();
			}

			$cLineByDocument[$eDocument['id']][$eLine['position']] = $eLine;

		}

		MappingLib::fillIncompatible($cLine);

		return $cLineByDocument;

	}

	public static function getNumberOrder(Line $eLine, \product\Product $eProduct): ?float {

		if($eLine['quantitySale'] !== NULL) {
			return $eLine['quantitySale'];
		}

		return self::getNumberRead($eLine, $eProduct);

	}

	public static function getNumberRead(Line $eLine, \product\Product $eProduct): ?float {

		if($eLine['quantity'] === NULL) {
			return NULL;
		}

		$eUnitProduct = $eProduct['unit'];

		if(
			$eLine['unit']->notEmpty() and
			$eUnitProduct->notEmpty()
		) {

			$conversion = \product\UnitLib::getConversion($eLine['unit'], $eUnitProduct);

			if($conversion !== NULL) {
				return round($eLine['quantity'] * ($eLine['packaging'] ?? 1.0) * $conversion, 3);
			}

		}

		// Une ligne dont le montant lu fait le prix de l'article (`Line::isAmountPricing()`), celle d'un état de
		// dépôt-vente ou d'un relevé de ventes : sans unité imprimée, sa quantité se lit dans celle du produit
		// (décidé le 2026-11-11), quand celle d'un bon de commande au prix du catalogue ne dit pas seule ce qui
		// est commandé
		if(
			$eUnitProduct->empty() or
			Line::isPiece($eUnitProduct) or
			($eLine['unit']->empty() and $eLine->isAmountPricing())
		) {
			return $eLine['quantity'];
		}

		return NULL;

	}

	/**
	 * La ligne qu'ouvre « Ajouter un article » (R-08). Le formulaire propose le numéro d'article sur une
	 * ligne qui en porte un ou sur un ticket de balance, donc la ligne neuve dit qu'elle n'en a pas.
	 * `vatOptional` dit que sa TVA peut rester vide (`acceptCreateWithoutVat()`), au montant qui manque au total du
	 * document. Avec un seul taux imprimé, un autre montant prendrait ce taux : `vatOptionalAmount` donne alors le seul
	 * montant accepté sans TVA, et vaut NULL quand tous le sont. `cLineControlled` sont les lignes du document, que
	 * `fillRemainder()` reprend.
	 */
	public static function getCreateElement(Document $eDocument): Line {

		$eStructure = \structure\Structure::getConnected();

		$cLine = self::getLinesControlled($eStructure, $eDocument);
		$amount = self::getAmountRemaining($eDocument, $cLine);

		$isVatOptional = self::isVatOptional($eStructure, $eDocument, $cLine, $amount);

		return new Line([
			'document' => $eDocument,
			'number' => NULL,
			'unit' => new \product\Unit(),
			'cLineControlled' => $cLine,
			'vatOptional' => $isVatOptional,
			'vatOptionalAmount' => ($isVatOptional and count(ReadLib::getVatRatesUsed($eDocument['vatRates'] ?? [])) === 1) ? $amount : NULL
		]);

	}

	/**
	 * L'article qui comble le manque du document à son total, proposé sous l'écart quand la lecture n'a
	 * pas pu le compléter seule (`ReadLib::getLinesRemainder()`). Sa TVA reprend celle qui manque quand
	 * le document en imprime une, et reste à saisir sinon : la deviner la fausserait. Elle le reste aussi quand les
	 * lignes portent déjà toute la TVA imprimée (`isVatCovered()`). Celle des autres lignes se compte comme au
	 * contrôle (`DocumentLib::getLinesVatProduct()`), dont le panneau reprend l'écart.
	 */
	public static function fillRemainder(\structure\Structure $eStructure, Line $eLine): void {

		$eDocument = $eLine['document'];

		if($eDocument['amountIncludingVat'] === NULL) {
			return;
		}

		$eLine['cLineControlled'] ??= self::getLinesControlled($eStructure, $eDocument);

		$cLine = $eLine['cLineControlled'];

		$eLine['quantity'] = 1.0;
		$eLine['amountIncludingVat'] = self::getAmountRemaining($eDocument, $cLine);

		// La TVA des lignes, calculée ligne à ligne, peut dépasser de quelques centimes celle qui est imprimée : un reste
		// négatif s'y propose à 0
		if($eDocument['vat'] === NULL or self::isVatCovered($eStructure, $eDocument, $cLine)) {
			$eLine['vatAmount'] = NULL;
		} else {
			$eLine['vatAmount'] = max(0.0, round($eDocument['vat'] - self::getLinesInBase($eDocument, $cLine)->sum('vatAmount'), 2));
		}

	}

	/**
	 * Ce qui manque aux lignes pour atteindre le total du document. L'ajout s'ouvre aussi sur un document en excédent, ou
	 * dont le total n'est pas lu : il ne manque alors rien.
	 */
	private static function getAmountRemaining(Document $eDocument, \Collection $cLine): float {

		if($eDocument['amountIncludingVat'] === NULL) {
			return 0.0;
		}

		return max(0.0, round($eDocument['amountIncludingVat'] - $cLine->sum('amountIncludingVat'), 2));

	}

	/**
	 * Les lignes portent déjà toute la base et toute la TVA que le document imprime : un article de plus n'y est pas
	 * compris, et une TVA nulle proposée d'office le dirait exonéré.
	 *
	 * @param \Collection $cLine les lignes du contrôle, celles de `getLinesControlled()`
	 */
	private static function isVatCovered(\structure\Structure $eStructure, Document $eDocument, \Collection $cLine): bool {

		if(
			$eStructure->hasVat() === FALSE or
			$eDocument->isOrder() or
			$eDocument['amountIncludingVat'] === NULL or
			$eDocument['vat'] === NULL or
			$eDocument['vatRates'] === NULL or
			in_array(NULL, array_column($eDocument['vatRates'], 'base'), TRUE)
		) {
			return FALSE;
		}

		$cLineInBase = self::getLinesInBase($eDocument, $cLine);

		$amountPrinted = array_sum(array_column($eDocument['vatRates'], 'base')) + array_sum(array_column($eDocument['vatRates'], 'vat'));

		return (
			round($amountPrinted - $cLineInBase->sum('amountIncludingVat'), 2) <= ReadLib::getRounding($cLineInBase->count()) and
			round($eDocument['vat'] - $cLineInBase->sum('vatAmount'), 2) <= 0.0
		);

	}

	private static function getLinesInBase(Document $eDocument, \Collection $cLine): \Collection {

		$positions = ReadLib::getOutOfBaseByDocument($eDocument, $cLine)['keys'] ?? [];

		return $cLine->find(fn(Line $eLine) => in_array($eLine['position'], $positions, TRUE) === FALSE);

	}

	/**
	 * Une ligne neuve s'ajoute sans sa TVA quand le document n'en imprime pas à y relire : la structure saisirait 0,
	 * qui vaut un taux nul et passe avant celui du produit. La ligne prend le taux de son produit comme une ligne lue,
	 * ou attend sa TVA, et l'import avec elle (R-22). Un document qui imprime sa TVA l'accepte aussi quand les autres
	 * lignes la portent déjà toute et que la répartition ne donnerait aucun taux à celle-ci.
	 */
	public static function acceptCreateWithoutVat(Line $e): bool {

		$eStructure = \structure\Structure::getConnected();

		return self::isVatOptional($eStructure, $e['document'], self::getLinesControlled($eStructure, $e['document']), $e['amountIncludingVat']);

	}

	/**
	 * @param \Collection $cLine les autres lignes du document, celles de `getLinesControlled()`
	 */
	private static function isVatOptional(\structure\Structure $eStructure, Document $eDocument, \Collection $cLine, float $amountIncludingVat): bool {

		if($eDocument['vatPrinted'] === FALSE) {
			return TRUE;
		}

		if(self::isVatCovered($eStructure, $eDocument, $cLine) === FALSE) {
			return FALSE;
		}

		$lines = array_values(ReadLib::getLinesPrinted($cLine, $eDocument['taxes']));
		$lines[] = ['amount' => $amountIncludingVat, 'vat' => NULL, 'rate' => NULL];

		return (array_last(self::shareVatPrinted($eDocument, $lines))['rate'] === NULL);

	}

	private static function getLinesControlled(\structure\Structure $eStructure, Document $eDocument): \Collection {

		$cLine = self::getByDocument($eDocument);

		return DocumentLib::getLinesVatProduct($eStructure, $eDocument, $cLine, MappingLib::getSuggestions($eStructure, $cLine));

	}

	/**
	 * @param array[] $lines
	 * @return array[]
	 */
	private static function shareVatPrinted(Document $eDocument, array $lines): array {
		return ReadLib::shareVat($lines, $eDocument['taxes'], $eDocument['vatRates'] ?? [], $eDocument['amountIncludingVat'], $eDocument['vat']);
	}

	/**
	 * Range chaque ligne dans le groupe de l'écran de vérification qui dit ce qui lui reste à faire
	 * (Q), posé dans `state` :
	 * - `error` : la TVA lue ne désigne aucun taux (R-22), ou le produit associé ne se vend plus dans
	 *   l'unité de la ligne (R-16) ; la ligne se corrige ou s'associe ailleurs avant l'import ;
	 * - `todo` : ni produit ni « sans produit », et rien à suggérer ;
	 * - `suggested` : à associer, avec une suggestion dans `eProductSuggested` (R-14) ;
	 * - `done` : associée à un produit, ou article sans produit ;
	 * - `deducted` : une ligne de rapport Z que les tickets déjà importés retirent à zéro, et qui
	 *   n'entre pas dans la vente (`DocumentLib::getControl()`, `positionsDeducted`).
	 * `rateUnknown` dit d'une ligne que sa TVA ne désigne aucun taux, `rateApparent` porte le taux imprimé
	 * d'une ligne en erreur de TVA, que sa raison cite, et
	 * `vatUnprinted` dit d'une ligne en erreur qu'elle n'imprime pas sa TVA et n'a pas de produit qui la
	 * donne. La TVA de chaque ligne est celle du contrôle, qui calcule celle que la ligne n'imprime pas
	 * (`DocumentLib::getLinesVatProduct()`).
	 * `rate` et les montants de `fillExcludingVat()` montrent la ligne d'un document imprimé hors taxes
	 * comme il l'imprime (R-45).
	 * `figures` porte les chiffres de la ligne dont la lecture fait douter, que l'écran marque pour que
	 * l'utilisateur les corrige s'il le faut (décidé le 2026-10-13) : `quantity` pour un article pesé lu
	 * sans quantité (`weight`), dont la quantité est le nombre de passages imprimé par la balance
	 * (`passages`, levé quand le prix du produit redonne le montant, décidé le 2026-11-04) ou dont le
	 * prix unitaire s'écarte de son prix habituel (`price`, avec les deux prix),
	 * `quantity` aussi pour une quantité qui ne se compte pas dans l'unité du produit (`unit`,
	 * `getFigureUnit()`), `number` pour le numéro qui recule (`numbers`, avec le numéro qui le précède), `amount`
	 * pour le « Divers » que la lecture a ajouté (`remainder`). Rend le nombre de lignes de chaque groupe,
	 * que l'écran compte dans ses titres et dans son cadenas.
	 *
	 * @param \product\Product[] $suggestions celles de `MappingLib::getSuggestions()`
	 * @param float[] $pricesUsual ceux de `getPricesUsualByDocument()`
	 * @return int[]
	 */
	public static function fillStates(\Collection $cLine, array $control, array $suggestions, array $pricesUsual = []): array {

		$states = ['error' => 0, 'todo' => 0, 'suggested' => 0, 'done' => 0, 'deducted' => 0];

		foreach($cLine as $eLine) {
			$eLine['vatAmount'] = $control['cLine'][$eLine['position']]['vatAmount'];
		}

		self::fillExcludingVat($cLine);

		foreach($cLine as $eLine) {

			$position = $eLine['position'];

			$eLine['eProductSuggested'] = $suggestions[$position] ?? new \product\Product();
			$eLine['unitIncompatible'] = (
				$eLine['product']->notEmpty() and
				$eLine->acceptProduct($eLine['product']) === FALSE
			);
			$eLine['rateUnknown'] = in_array($position, $control['rateUnknown'], TRUE);
			$eLine['vatUnprinted'] = ($eLine['rateUnknown'] and DocumentLib::isVatUnprinted($eLine));
			$eLine['rateApparent'] = ($eLine['rateUnknown'] and $eLine['vatUnprinted'] === FALSE) ? DocumentLib::getRateApparent($eLine) : NULL;
			$eLine['rate'] = $control['rates'][$position];
			$eLine['figures'] = self::getFigures($eLine, $control['doubts'], $pricesUsual);

			if($eLine['rateUnknown'] or $eLine['unitIncompatible']) {
				$eLine['state'] = 'error';
			} else if($eLine['product']->notEmpty() or $eLine['free']) {
				$eLine['state'] = 'done';
			} else if(in_array($position, $control['positionsDeducted'], TRUE)) {
				$eLine['state'] = 'deducted';
			} else if($eLine['eProductSuggested']->notEmpty()) {
				$eLine['state'] = 'suggested';
			} else {
				$eLine['state'] = 'todo';
			}

			$eLine['quantityMissing'] = ($eLine['state'] !== 'todo' and in_array($position, $control['quantityMissing'], TRUE));

			$states[$eLine['state']]++;

		}

		return $states;

	}

	private static function getFigures(Line $eLine, array $doubts, array $pricesUsual): array {

		$figures = [];
		$figureUnit = self::getFigureUnit($eLine);

		if(array_key_exists('weight', $doubts) and DocumentLib::isWeightless($eLine, $eLine['eProductSuggested'])) {
			$figures['quantity'] = ['doubt' => 'weight'];
		} else if($figureUnit !== NULL) {
			$figures['quantity'] = $figureUnit;
		} else if(
			$eLine['quantityPassages'] and
			self::isPassagesPriced($eLine) === FALSE
		) {
			$figures['quantity'] = ['doubt' => 'passages'];
		} else if(self::isPriceUnusual($eLine, $pricesUsual)) {
			$figures['quantity'] = ['doubt' => 'price', 'price' => round(self::getPrice($eLine), 2)] + self::getPriceDeparted($eLine, $pricesUsual);
		}

		if(array_key_exists('numbers', $doubts) and $doubts['numbers']['position'] === $eLine['position']) {
			$figures['number'] = ['doubt' => 'numbers', 'previous' => $doubts['numbers']['from']];
		}

		if(array_key_exists('remainder', $doubts) and DocumentLib::isRemainder($eLine)) {
			$figures['amount'] = ['doubt' => 'remainder'];
		}

		return $figures;

	}

	/**
	 * Le doute d'une quantité qui ne se compte pas dans l'unité du produit, associé ou à défaut suggéré,
	 * quand celui-ci se vend en nombre entier (pièce, botte, barquette) : « 8,484 » de mesclun au kg sur
	 * un état de dépôt-vente qui n'imprime pas son unité, vers un Mesclun à la pièce. La vente
	 * porterait sinon 8,484 pièces sans rien en dire (décidé le 2026-11-13, sans retenir l'import). Une
	 * ligne de commande qui imprime une unité de poids ou de volume, que rien ne convertit en pièces, en
	 * doute aussi, même à un nombre entier de kilos, tant que la quantité vendue n'est pas saisie ; pas
	 * « 9 × 580 g », dont l'unité est celle du contenu et la quantité un nombre de pots. `number` est la
	 * quantité que la vente prendrait, NULL quand le doute vient de l'unité imprimée. Rend NULL quand la
	 * quantité ne fait pas douter.
	 */
	private static function getFigureUnit(Line $eLine): ?array {

		$eProduct = $eLine['product']->notEmpty() ? $eLine['product'] : $eLine['eProductSuggested'];

		if(self::isCounted($eLine, $eProduct) === FALSE) {
			return NULL;
		}

		$number = $eLine->isOrder() ? self::getNumberOrder($eLine, $eProduct) : $eLine['quantity'];

		if($number !== NULL and $number !== round($number)) {
			return ['doubt' => 'unit', 'product' => $eProduct, 'number' => $number];
		}

		if(
			$eLine['quantitySale'] === NULL and
			self::isUnitUnconverted($eLine, $eProduct)
		) {
			return ['doubt' => 'unit', 'product' => $eProduct, 'number' => NULL];
		}

		return NULL;

	}

	/**
	 * Dit d'une ligne de commande que sa quantité lue ne se compte pas dans l'unité du produit, que la
	 * quantité vendue soit saisie ou non : le doute de `getFigureUnit()` avant la saisie. Le montant lu
	 * est alors celui de la quantité saisie, et non le produit d'un prix unitaire lu dans une autre unité
	 * (décidé le 2026-11-13).
	 */
	public static function isReadUncounted(Line $eLine, \product\Product $eProduct): bool {

		if(self::isCounted($eLine, $eProduct) === FALSE) {
			return FALSE;
		}

		$numberRead = self::getNumberRead($eLine, $eProduct);

		return (
			($numberRead !== NULL and $numberRead !== round($numberRead)) or
			self::isUnitUnconverted($eLine, $eProduct)
		);

	}

	/**
	 * Un produit qui se vend en nombre entier, pour une ligne qui n'est pas sans produit.
	 */
	private static function isCounted(Line $eLine, \product\Product $eProduct): bool {

		if(
			$eLine['free'] or
			$eProduct->empty() or
			$eProduct['unit']->empty() or
			$eProduct['unit']['type'] !== \product\Unit::INTEGER
		) {
			return FALSE;
		}

		// Un produit qui ne va pas avec l'unité de la ligne met déjà la ligne en erreur, qui le dit (R-16)
		return $eLine->acceptProduct($eProduct);

	}

	/**
	 * Une ligne de commande qui imprime une unité que rien ne convertit dans celle du produit, hors
	 * contenu imprimé (« 9 × 580 g »).
	 */
	private static function isUnitUnconverted(Line $eLine, \product\Product $eProduct): bool {

		return (
			$eLine->isOrder() and
			$eLine['packaging'] === NULL and
			$eLine['unit']->notEmpty() and
			Line::isPiece($eLine['unit']) === FALSE and
			\product\UnitLib::getConversion($eLine['unit'], $eProduct['unit']) === NULL
		);

	}

	/**
	 * Le produit dont le prix dit si les passages d'une ligne sont ses pièces : l'associé, à défaut le
	 * suggéré, vide quand il n'a pas de prix particulier.
	 */
	private static function getProductPriced(Line $eLine): \product\Product {

		$eProduct = $eLine['product']->notEmpty() ? $eLine['product'] : $eLine['eProductSuggested'];

		if(
			$eProduct->empty() or
			$eProduct['privatePrice'] === NULL
		) {
			return new \product\Product();
		}

		return $eProduct;

	}

	/**
	 * Les passages sont les pièces vendues quand ils redonnent au centime le montant lu au prix
	 * particulier du produit, palier compris, comme le prendrait l'article d'une vente
	 * (`\selling\Item::getPriceStepsUnitPrice()`). Ce prix et le montant lu sont tous deux TTC (R-20).
	 * Le montant se compare sans son signe : la quantité d'une ligne de retour est lue positive et son
	 * montant négatif. Sans produit à prix particulier, rien ne dit que les passages sont des pièces, et
	 * un montant nul ne le dit pas non plus : un prix nul le redonne pour toute quantité.
	 */
	private static function isPassagesPriced(Line $eLine): bool {

		$eProduct = self::getProductPriced($eLine);

		if($eProduct->empty()) {
			return FALSE;
		}

		$eItem = new \selling\Item([
			'priceSteps' => $eProduct['privatePriceSteps'],
			'unitPrice' => $eProduct['privatePrice'],
			'unitPriceInitial' => $eProduct['privatePriceInitial'],
		]);

		return (
			$eLine['amountIncludingVat'] !== NULL and
			$eLine['amountIncludingVat'] !== 0.0 and
			round($eLine['quantity'] * $eItem->getPriceStepsUnitPrice($eLine['quantity']), 2) === abs($eLine['amountIncludingVat'])
		);

	}

	/**
	 * Le prix unitaire habituel de chaque article d'un rapport de balance : la médiane de son prix TTC sur
	 * les dix derniers rapports importés de la même balance ou dont la balance n'est pas lue, de tous quand
	 * le rapport ne dit pas sa balance, par produit associé et par numéro d'article. Un numéro n'a de sens
	 * que sur sa balance, que les rapports ne disent pas toujours, et un rapport lu mais pas importé n'a
	 * été vérifié par personne. Une ligne sans numéro, « Divers » compris, n'en donne pas (`isPriced()`),
	 * et un article dont les prix varient n'en a pas (`PRICES_MINIMUM`, `PRICES_SPREAD`). Les rapports se
	 * lisent avant leurs lignes, MySQL refusant un `LIMIT` dans un `IN (sous-requête)`.
	 *
	 * @return float[] indexés par `getPriceKeys()`
	 */
	public static function getPricesUsualByDocument(Document $eDocument, \Collection $cLine): array {

		if(
			$eDocument['type'] !== Document::BALANCE or
			$cLine->contains(fn(Line $eLine) => self::isPriced($eLine)) === FALSE
		) {
			return [];
		}

		$cDocument = Document::model()
			->select('id')
			->whereType(Document::BALANCE)
			->whereStatus(Document::IMPORTED)
			->or(
				fn() => $this->whereScale($eDocument['scale']),
				fn() => $this->whereScale(NULL),
				if: $eDocument['scale'] !== NULL
			)
			->whereId('!=', $eDocument['id'])
			->sort(['documentDate' => SORT_DESC, 'id' => SORT_DESC])
			->getCollection(0, self::PRICES_DOCUMENTS);

		if($cDocument->empty()) {
			return [];
		}

		$cLineUsual = Line::model()
			->select(['number', 'product', 'quantity', 'amountIncludingVat'])
			->whereDocument('IN', $cDocument)
			->whereNumber('!=', NULL)
			->getCollection();

		$prices = [];

		// Une ligne importée compte pour son produit et pour son numéro, comme la ligne lue se compare aux
		// deux (`getPriceKeys()`)
		foreach($cLineUsual as $eLineUsual) {

			$price = self::getPrice($eLineUsual);

			if($price === NULL) {
				continue;
			}

			if($eLineUsual['product']->notEmpty()) {
				$prices['product '.$eLineUsual['product']['id']][] = $price;
			}

			$prices['number '.$eLineUsual['number']][] = $price;

		}

		$pricesUsual = [];

		foreach($prices as $key => $values) {

			$priceUsual = self::getPriceStable($values);

			if($priceUsual !== NULL) {
				$pricesUsual[$key] = $priceUsual;
			}

		}

		return $pricesUsual;

	}

	/**
	 * Le nombre de lignes dont le prix unitaire s'écarte du prix habituel de leur article
	 * (`isPriceUnusual()`), que la lecture compare entre deux lectures d'un même ticket (`ReadLib`).
	 */
	public static function countPricesUnusual(Document $eDocument, \Collection $cLine): int {

		$pricesUsual = self::getPricesUsualByDocument($eDocument, $cLine);

		return $cLine->find(fn(Line $eLine) => self::isPriceUnusual($eLine, $pricesUsual))->count();

	}

	/**
	 * Un prix unitaire lu plus de deux fois au-dessus ou en dessous du prix habituel de son produit
	 * associé ou de son numéro (`PRICE_GAP_MAX`). Les deux se regardent : un ticket décalé donne à une
	 * ligne le montant de l'article voisin sous son numéro, ou le produit de l'article voisin par la
	 * mémoire des correspondances, qui lit le libellé. Un prix lu à zéro sur une quantité est inhabituel
	 * aussi : un article de balance ne se vend pas pour rien.
	 *
	 * @param float[] $pricesUsual ceux de `getPricesUsualByDocument()`
	 */
	public static function isPriceUnusual(Line $eLine, array $pricesUsual): bool {
		return (self::getPriceDeparted($eLine, $pricesUsual) !== []);
	}

	/**
	 * Le prix habituel dont le prix lu s'écarte (`usual`), et ce qui le donne (`by`, `product` ou
	 * `number`), le produit d'abord ; vide quand le prix lu reste dans les bornes ou qu'aucun ne le donne.
	 *
	 * @return array{usual?: float, by?: string}
	 */
	private static function getPriceDeparted(Line $eLine, array $pricesUsual): array {

		if(self::isPriced($eLine) === FALSE) {
			return [];
		}

		$priceRead = self::getPrice($eLine);

		if($priceRead === NULL) {
			return [];
		}

		foreach(self::getPriceKeys($eLine) as $by => $key) {

			$priceUsual = $pricesUsual[$key] ?? NULL;

			if(
				$priceUsual !== NULL and
				($priceRead > $priceUsual * self::PRICE_GAP_MAX or $priceRead < $priceUsual / self::PRICE_GAP_MAX)
			) {
				return ['usual' => round($priceUsual, 2), 'by' => $by];
			}

		}

		return [];

	}

	// Une ligne sans numéro, « Divers » compris, ne désigne aucun article de la balance
	private static function isPriced(Line $eLine): bool {
		return ($eLine['number'] !== NULL);
	}

	private static function getPrice(Line $eLine): ?float {

		if($eLine['amountIncludingVat'] === NULL or $eLine['quantity'] === NULL or $eLine['quantity'] <= 0.0) {
			return NULL;
		}

		return $eLine['amountIncludingVat'] / $eLine['quantity'];

	}

	/**
	 * Les clés de `getPricesUsualByDocument()` qui désignent l'article d'une ligne : son produit associé,
	 * puis son numéro sur la balance.
	 *
	 * @return array{product?: string, number: string}
	 */
	private static function getPriceKeys(Line $eLine): array {

		$keys = [];

		if($eLine['product']->notEmpty()) {
			$keys['product'] = 'product '.$eLine['product']['id'];
		}

		$keys['number'] = 'number '.$eLine['number'];

		return $keys;

	}

	/**
	 * La médiane des prix d'un article, quand ils sont assez nombreux et assez proches (`PRICES_MINIMUM`,
	 * `PRICES_SPREAD`), NULL sinon. Deux prix n'ont pas de majorité : ils doivent s'accorder entre eux.
	 */
	private static function getPriceStable(array $values): ?float {

		if(count($values) < self::PRICES_MINIMUM) {
			return NULL;
		}

		sort($values);
		$middle = intdiv(count($values), 2);

		$median = (count($values) % 2 === 1) ? $values[$middle] : ($values[$middle - 1] + $values[$middle]) / 2;

		if($median <= 0.0) {
			return NULL;
		}

		if(count($values) === 2) {
			return ($values[1] <= $values[0] * (1 + self::PRICES_SPREAD)) ? $median : NULL;
		}

		$close = array_filter($values, fn(float $value) => (
			$value <= $median * (1 + self::PRICES_SPREAD) and
			$value >= $median / (1 + self::PRICES_SPREAD)
		));

		return (count($close) * 2 > count($values)) ? $median : NULL;

	}

	/**
	 * Pose `amountExcludingVat` et `unitPriceExcludingVat`, qui montrent la ligne d'un document imprimé
	 * hors taxes comme il l'imprime (R-45), avant comme après l'import. Le montant TTC reste celui qui
	 * fait foi (R-20) ; une ligne de commande qui n'imprime que son HT (`amountExcludingVatPrinted`) n'a
	 * pas d'autre montant.
	 */
	public static function fillExcludingVat(\Collection $cLine): void {

		foreach($cLine as $eLine) {

			if($eLine['amountIncludingVat'] === NULL and $eLine['amountExcludingVatPrinted'] !== NULL) {
				$eLine['amountExcludingVat'] = $eLine['amountExcludingVatPrinted'];
				$eLine['unitPriceExcludingVat'] = ($eLine['quantity'] > 0.0) ? round($eLine['amountExcludingVat'] / $eLine['quantity'], 2) : NULL;
				continue;
			}

			if($eLine['amountIncludingVat'] === NULL or $eLine['vatAmount'] === NULL) {
				$eLine['amountExcludingVat'] = NULL;
				$eLine['unitPriceExcludingVat'] = NULL;
				continue;
			}

			$eLine['amountExcludingVat'] = round($eLine['amountIncludingVat'] - $eLine['vatAmount'], 2);
			$eLine['unitPriceExcludingVat'] = ($eLine['quantity'] > 0.0) ? round($eLine['amountExcludingVat'] / $eLine['quantity'], 2) : NULL;

		}

	}

	/**
	 * Le prix unitaire d'une ligne de commande ou de feuille, que son tableau montre avant le produit : le prix
	 * TTC lu tant que la ligne n'a pas de produit, puis le même prix ramené HT au taux du produit, celui que
	 * l'import donne à l'article (un prix saisi sur la ligne ou celui du catalogue restent dans le tableau de la
	 * vente). Sans montant lu, la ligne n'a pas de prix, et sa roue ne propose pas d'en faire un
	 * article sans produit (`Line::acceptFree()`) ; un produit sans taux connu n'en donne pas non plus.
	 * `unitPriceTaxes` reste NULL pour une structure sans TVA, comme `Sale::getTaxes()`.
	 */
	public static function fillUnitPrice(\structure\Structure $eStructure, \Collection $cLine): void {

		foreach($cLine as $eLine) {

			$eLine['unitPriceShown'] = NULL;
			$eLine['unitPriceTaxes'] = NULL;

			if($eLine['amountIncludingVat'] === NULL or $eLine['quantity'] === NULL or $eLine['quantity'] <= 0.0) {
				continue;
			}

			$unitPrice = $eLine['amountIncludingVat'] / $eLine['quantity'];

			if($eLine['product']->empty()) {
				$eLine['unitPriceShown'] = round($unitPrice, 2);
				$eLine['unitPriceTaxes'] = $eStructure->hasVat() ? \selling\Sale::INCLUDING : NULL;
				continue;
			}

			$vat = ($eLine['product']['profile'] === \product\Product::SHIPPING) ?
				$eStructure->conf(\selling\Configuration::class)['defaultVatShipping'] :
				$eLine['product']['vat'];

			$rate = ($vat === NULL) ? NULL : \product\ProductSetting::getVatRate($eStructure, $vat);

			if($rate === NULL) {
				continue;
			}

			$eLine['unitPriceShown'] = round($unitPrice / (1 + $rate / 100), 2);
			$eLine['unitPriceTaxes'] = $eStructure->hasVat() ? \selling\Sale::EXCLUDING : NULL;

		}

	}

	/**
	 * Une ligne ajoutée à la main (R-08) se range après les lignes lues, et reste à associer comme
	 * elles. Les lignes lues gardent la position de la lecture (`createCollection()`).
	 */
	public static function create(Line $e): void {

		$e->expects(['document']);

		// Deux « Ajouter un article » lancés ensemble prendraient la même position, et `getByDocument()`, qui
		// indexe les lignes par position, en perdrait une. Le ticket verrouillé les fait passer l'un après
		// l'autre ; le verrou est la première lecture de la transaction, donc le maximum se lit après lui
		// et voit la ligne du premier
		Line::model()->beginTransaction();

			$eDocument = self::lockDocument($e);

			if(self::acceptLocked($eDocument) === FALSE) {
				Line::model()->commit();
				return;
			}

			$e['position'] = Line::model()
				->whereDocument($e['document'])
				->getValue(new \Sql('IFNULL(MAX(position) + 1, 0)', 'int'));

			if($eDocument->isOrder() === FALSE) {

				$eStructure = \structure\Structure::getConnected();

				// Ajoutée sans sa TVA (`acceptCreateWithoutVat()`), elle est dans l'état d'une ligne lue sans taux. Avec une TVA
				// au taux du document tant que les autres lignes ne couvrent pas sa base, elle y est comprise : sans ce taux,
				// elle passerait pour désignée hors de la base
				if($e['vatAmount'] === NULL) {
					$e['vatAmount'] = 0.0;
					$e['vatDeduced'] = TRUE;
				} else if(self::isVatCovered($eStructure, $eDocument, self::getLinesControlled($eStructure, $eDocument)) === FALSE) {
					$e['vatRate'] = ReadLib::getRateSingleFromVat($e['amountIncludingVat'], $e['vatAmount'], Document::INCLUDING, $eDocument['vatRates'] ?? []);
				}

			}

			parent::create($e);

			self::shareVat($eDocument);

		Line::model()->commit();

		self::synchronizeRegister($e);

	}

	/**
	 * Une correction qui porte un montant ou la TVA rejoue la répartition de la TVA déduite
	 * (`shareVat()`) ; l'association à un produit n'en porte aucun et s'écrit seule. Le formulaire
	 * reposte toujours la TVA qu'il a montrée, celle du contrôle (`getControlled()`) : reprise telle
	 * quelle, elle laisse la ligne déduite et ne s'écrit pas, pour que la TVA calculée au taux du
	 * produit continue de suivre le produit et le montant. Différente, elle devient celle de la ligne,
	 * que ni la répartition ni le calcul ne touchent plus, et sur un document hors taxes qui porte une
	 * TVA, elle garde le HT imprimé et fait monter le TTC, sauf si le TTC a été tapé avec elle ou si l'article
	 * est hors de la base imprimée : le total payé le compte sans TVA en plus, et sa TVA en fait partie. Vidée,
	 * elle revient au calcul : la ligne redevient déduite, et la répartition ou le taux du produit lui
	 * rendent sa TVA. Saisie sur une ligne qui peut être hors de la base (`chooseOutOfBase()`), elle l'en
	 * désigne : la ligne perd le taux que la lecture lui a donné. Vidée ensuite, elle le reçoit de la répartition, sauf
	 * si elle est la seule du montant de l'écart, qui la désigne alors sans TVA.
	 * Associer un produit ne la rend pas au calcul (décidé le 2026-11-10).
	 */
	public static function update(Line $e, array $properties): void {

		if(array_intersect($properties, ['amountIncludingVat', 'vatAmount']) === []) {

			$properties = self::prepareQuantity($e, $properties);

			parent::update($e, $properties);

			if(array_intersect($properties, \selling\ExternalRegisterLib::FINGERPRINT) !== []) {
				self::synchronizeRegister($e);
			}

			return;

		}

		Line::model()->beginTransaction();

			$eDocument = self::lockDocument($e);

			if(self::acceptLocked($eDocument) === FALSE) {
				Line::model()->commit();
				return;
			}

			$properties = self::prepareQuantity($e, $properties);

			if(in_array('vatAmount', $properties) and $e['vatAmount'] === NULL and $eDocument->isOrder() === FALSE) {

				// Le formulaire montre le TTC, et `shareVat()` relit le HT d'un document hors taxes par la TVA
				// en base : sans la TVA montrée retirée ici, le HT de la ligne prendrait l'ancienne TVA. Sans TVA
				// au document, le montant posté est celui que le contrôle rapproche du total lu, comme plus bas
				$eLineControlled = self::getControlled(\structure\Structure::getConnected(), $eDocument, $e);

				if(
					$eDocument['taxes'] === Document::EXCLUDING and
					$eDocument['vat'] !== NULL and
					$eLineControlled['outOfBase'] === FALSE
				) {
					$e['amountIncludingVat'] = round($e['amountIncludingVat'] - $eLineControlled['vatAmount'], 2);
					$properties = array_values(array_unique([...$properties, 'amountIncludingVat']));
				}

				$e['vatAmount'] = 0.0;
				$e['vatDeduced'] = TRUE;
				$properties[] = 'vatDeduced';

			} else if(in_array('vatAmount', $properties)) {

				$eLineControlled = self::getControlled(\structure\Structure::getConnected(), $eDocument, $e);

				if($eLineControlled['vatDeduced']) {

					if($eLineControlled['vatShown'] === $e['vatAmount']) {
						$properties = array_values(array_diff($properties, ['vatAmount']));
					} else {
						$e['vatDeduced'] = FALSE;
						$properties[] = 'vatDeduced';
					}

				}

				$isChosen = self::chooseOutOfBase($eDocument, $e, $eLineControlled);

				if($isChosen) {
					$properties = array_values(array_unique([...$properties, 'amountIncludingVat', 'vatRate']));
				}

				// Un document hors taxes imprime le HT de la ligne, et le formulaire reposte le TTC qu'il montrait
				// avec l'ancienne TVA : une TVA saisie garde ce HT et fait monter le TTC. Le contrôle rapproche la
				// somme des TTC du total lu (`DocumentLib::getControl()`), qui ne compte la TVA que si le document
				// en porte une : sans elle, faire monter le TTC bloquerait l'import, et le montant posté reste tel
				// quel. Un TTC tapé avec la TVA est celui de l'utilisateur, et reste aussi
				if(
					$eDocument['taxes'] === Document::EXCLUDING and
					$eDocument['vat'] !== NULL and
					$eLineControlled['outOfBase'] === FALSE and
					$isChosen === FALSE and
					$eLineControlled['vatAmount'] !== $e['vatAmount'] and
					$eLineControlled['amountIncludingVat'] === $e['amountIncludingVat']
				) {
					$e['amountIncludingVat'] = round($e['amountIncludingVat'] - $eLineControlled['vatAmount'] + $e['vatAmount'], 2);
					$properties = array_values(array_unique([...$properties, 'amountIncludingVat']));
				}

			}

			parent::update($e, $properties);

			self::shareVat($eDocument);

		Line::model()->commit();

		if(array_intersect($properties, \selling\ExternalRegisterLib::FINGERPRINT) !== []) {
			self::synchronizeRegister($e);
		}

	}

	/**
	 * La TVA saisie désigne la ligne comme hors de la base imprimée, si son montant tient dans ce qui reste de l'écart.
	 * Une ligne qui n'imprime pas sa TVA est désignée jusqu'au montant de l'écart, même quand d'autres ont pris ce reste : retirer sa TVA à celles de
	 * la base la perdrait, et l'écran dit que l'écart est dépassé.
	 * Rend FALSE quand la saisie ne la désigne pas, ou qu'elle l'est déjà.
	 */
	private static function chooseOutOfBase(Document $eDocument, Line $e, Line $eLineControlled): bool {

		$gap = $eLineControlled['gap'];

		if(
			$gap === NULL or
			($eLineControlled['outOfBase'] and $eLineControlled['vatDeduced'] === FALSE) or
			in_array($eLineControlled['vatRate'], [NULL, $gap['rate']], TRUE) === FALSE or
			$eLineControlled['vatShown'] === $e['vatAmount']
		) {
			return FALSE;
		}

		// Le total d'un document hors taxes compte l'article sans TVA en plus : la part que la répartition avait
		// ajoutée au TTC montré s'en retire
		$amountIncludingVat = (
			$eDocument['taxes'] === Document::EXCLUDING and
			$eLineControlled['vatDeduced'] and
			$eLineControlled['amountIncludingVat'] === $e['amountIncludingVat']
		) ? round($e['amountIncludingVat'] - $eLineControlled['vatAmount'], 2) : $e['amountIncludingVat'];

		$rounding = ReadLib::getRounding($eLineControlled['cLineDocument']->count());

		$amountMax = $eLineControlled['vatDeduced'] ? $gap['amount'] : $gap['remaining'];

		if(
			$amountMax === 0.0 or
			$amountIncludingVat <= 0.0 or
			$amountIncludingVat > round($amountMax + $rounding, 2)
		) {
			return FALSE;
		}

		$e['amountIncludingVat'] = $amountIncludingVat;
		$e['vatRate'] = NULL;

		return TRUE;

	}

	/**
	 * La TVA saisie sur une ligne sans produit d'une feuille importée par adhérent, dont le montant ne bouge
	 * pas. Vidée, elle redevient celle que la feuille n'imprime pas, et 0 est un taux nul : `update()`, qui
	 * lit l'un et l'autre autrement sur une commande, donnerait 0 % à toutes les ventes de la feuille.
	 */
	public static function updateVat(Line $e): void {

		$e['vatDeduced'] = ($e['vatAmount'] === NULL);
		$e['vatAmount'] ??= 0.0;

		Line::model()->beginTransaction();

			if(self::acceptLocked(self::lockDocument($e)) === FALSE) {
				Line::model()->commit();
				return;
			}

			parent::update($e, ['vatAmount', 'vatDeduced']);

		Line::model()->commit();

	}

	/**
	 * La ligne d'un adhérent reçoit le produit de la ligne de la feuille, ou l'absence de produit avec le taux
	 * de TVA que cette ligne désigne (`$rate`, NULL pour une ligne associée, qui prend le taux du produit) :
	 * le montant de TVA de la feuille est celui de tous ses adhérents. Écrite sans `update()`, qui verrouille
	 * le document et relit ses suggestions à chaque ligne, jusqu'à `ReadAmapjLib::MEMBERS_ARTICLES_MAX` fois par import.
	 */
	public static function writeMember(Line $e, Line $eLineSheet, ?float $rate): void {

		$e['product'] = $eLineSheet['product'];
		$e['free'] = $eLineSheet['free'];

		$properties = ['product', 'free'];

		if($rate !== NULL) {
			$e['vatRate'] = $rate;
			$e['vatAmount'] = ReadLib::getVatFromRate($e['amountIncludingVat'], $rate, Document::INCLUDING);
			$properties = [...$properties, 'vatRate', 'vatAmount'];
		}

		parent::update($e, $properties);

	}

	/**
	 * Une quantité corrigée n'est plus le nombre de passages imprimé par la balance : la ligne perd son
	 * doute (`quantityPassages`), et avec lui l'attente du poids d'un produit pesé. Le formulaire reposte
	 * toujours la quantité, et une quantité reprise telle quelle garde le doute.
	 */
	private static function prepareQuantity(Line $e, array $properties): array {

		if(in_array('quantity', $properties) === FALSE) {
			return $properties;
		}

		$eLineSaved = Line::model()
			->select(['quantity', 'quantityPassages'])
			->whereId($e['id'])
			->get();

		if($eLineSaved['quantityPassages'] and $eLineSaved['quantity'] !== $e['quantity']) {
			$e['quantityPassages'] = FALSE;
			$properties[] = 'quantityPassages';
		}

		return $properties;

	}

	public static function delete(Line $e): void {

		$e->expects(['document']);

		Line::model()->beginTransaction();

			$eDocument = self::lockDocument($e);

			if(self::acceptLocked($eDocument) === FALSE) {
				Line::model()->commit();
				return;
			}

			parent::delete($e);

			self::shareVat($eDocument);

		Line::model()->commit();

		self::synchronizeRegister($e);

	}

	/**
	 * Une ligne ajoutée, retirée ou corrigée dans ce que le registre en garde change la comparaison avec
	 * la lecture (`ExternalRegisterLib::getFingerprints()`). L'association à un produit n'y entre pas. Le registre
	 * s'écrit après la transaction la plus haute, comme dans `DocumentLib::create()` : `updateAssociated()` appelle
	 * `update()` dans la sienne, et un interblocage avalé par le registre y aurait défait la ligne.
	 */
	private static function synchronizeRegister(Line $e): void {

		$e->expects(['document']);

		$eStructure = \structure\Structure::getConnected();
		$documentId = $e['document']['id'];

		Line::model()->afterCommit(
			'external-register-'.$eStructure['id'].'-'.$documentId,
			fn() => \selling\ExternalRegisterLib::synchronizeDocument($eStructure, $documentId)
		);

	}

	/**
	 * Le document de la ligne, verrouillé avec ce que la répartition et `getControlled()` lisent. C'est
	 * la première lecture de la transaction de chaque écriture d'une ligne, comme dans l'import
	 * (`ImportLib::import()`) : deux
	 * transactions qui verrouillent le document avant ses lignes ne s'attendent jamais en croix.
	 */
	private static function lockDocument(Line $e): Document {

		return Document::model()
			->select(['id', 'type', 'status', 'sheet', 'taxes', 'amountIncludingVat', 'vat', 'vatRates', 'vatPrinted'])
			->whereId($e['document'])
			->getForUpdate();

	}

	/**
	 * Le document verrouillé reçoit encore une écriture de ligne : la page l'a jugé avant la transaction, et un import,
	 * un abandon ou une suppression a pu le fermer depuis. Un refus est posé en fail.
	 */
	private static function acceptLocked(Document $eDocument): bool {

		if($eDocument->notEmpty() and $eDocument->acceptImportAlone()) {
			return TRUE;
		}

		Document::fail('status');
		return FALSE;

	}

	/**
	 * Rejoue sur les lignes en base la TVA que la lecture a déduite (`ReadLib::shareVat()`), pour que la
	 * somme des lignes retombe sur la ventilation imprimée après une ligne supprimée, ajoutée ou corrigée.
	 * Le montant qui ne bouge pas est celui que le document imprime par ligne : le TTC d'un document TTC,
	 * le HT d'un document hors taxes, dont le TTC suit alors la TVA répartie (R-45). Seules les lignes dont
	 * la TVA ou le taux change s'écrivent, et par le CRUD du module : `update()` rejouerait la répartition.
	 * Le taux s'écrit avec la TVA : sans lui, une ligne lue sans taux passerait encore pour une ligne dont
	 * la TVA n'est pas imprimée (`DocumentLib::isVatUnprinted()`).
	 */
	private static function shareVat(Document $eDocument): void {

		$cLine = Line::model()
			->select(['id', 'amountIncludingVat', 'vatAmount', 'vatRate', 'vatDeduced'])
			->whereDocument($eDocument)
			->sort(['position' => SORT_ASC])
			->getCollection(index: 'id');

		if($cLine->find(fn(Line $eLine) => $eLine['vatDeduced'])->empty()) {
			return;
		}

		$excluding = ($eDocument['taxes'] === Document::EXCLUDING);

		$lines = self::shareVatPrinted($eDocument, ReadLib::getLinesPrinted($cLine, $eDocument['taxes']));

		foreach($cLine as $eLine) {

			$line = $lines[$eLine['id']];

			if(
				$eLine['vatDeduced'] === FALSE or
				($line['vat'] === $eLine['vatAmount'] and $line['rate'] === $eLine['vatRate'])
			) {
				continue;
			}

			$eLine['vatAmount'] = $line['vat'];
			$eLine['vatRate'] = $line['rate'];

			if($excluding) {
				$eLine['amountIncludingVat'] = round($line['amount'] + $line['vat'], 2);
				parent::update($eLine, ['vatAmount', 'vatRate', 'amountIncludingVat']);
			} else {
				parent::update($eLine, ['vatAmount', 'vatRate']);
			}

		}

	}

	/**
	 * Associe la ligne à son produit, ou en fait un article sans produit : l'un efface l'autre (R-15).
	 * `$origin` est le geste, celui de `getPropertiesUpdate()` dont `$e` porte la propriété construite :
	 * l'autre propriété est celle que la ligne avait, et c'est elle qu'il faut effacer, quelle qu'elle
	 * soit (une ligne sans produit qu'on associe garde `free` vrai jusqu'ici). Le prix saisi sur une ligne
	 * de commande l'était pour le produit d'avant, la ligne repart du prix du client, et la quantité vendue,
	 * saisie dans l'unité de ce produit, repart de la quantité lue.
	 */
	public static function associate(Line $e, string $origin): void {

		match($origin) {
			'product' => $e['free'] = FALSE,
			'free' => $e['product'] = new \product\Product(),
		};

		$e['unitPrice'] = NULL;
		$e['quantitySale'] = NULL;

		// Le verrou est ici et non dans le chemin court d'`update()`, que l'import emprunte sur un document qu'il vient
		// de passer importé
		Line::model()->beginTransaction();

			if(self::acceptLocked(self::lockDocument($e)) === FALSE) {
				Line::model()->commit();
				return;
			}

			self::update($e, ['product', 'free', 'unitPrice', 'quantitySale']);

		Line::model()->commit();

	}

	/**
	 * La correction d'une ligne qui change aussi son produit. La TVA postée se compare d'abord à celle que le formulaire a
	 * montrée, calculée au taux du produit d'avant : associée la première, la ligne prendrait cette TVA pour une saisie.
	 */
	public static function updateAssociated(Line $e, string $origin): void {

		Line::model()->beginTransaction();

			// Le même verrou que les deux écritures qui suivent, pour qu'un document fermé entre-temps ne se dise qu'une fois
			if(self::acceptLocked(self::lockDocument($e)) === FALSE) {
				Line::model()->commit();
				return;
			}

			self::update($e, self::getPropertiesUpdate());
			self::associate($e, $origin);

		Line::model()->commit();

	}

	public static function updateSale(Line $e, \product\Product $eProductSuggested): void {

		$values = $e->extracts(['unitPrice', 'quantitySale']);

		$fw = new \FailWatch();

		Line::model()->beginTransaction();

			if(self::acceptLocked(self::lockDocument($e)) === FALSE) {
				Line::model()->commit();
				$fw->validate();
			}

			if($e['product']->empty() and $eProductSuggested->notEmpty()) {
				$e['product'] = $eProductSuggested;
				self::associate($e, 'product');
			}

			$e->merge($values);

			self::update($e, ['unitPrice', 'quantitySale']);

		Line::model()->commit();

	}

	/**
	 * Crée le produit depuis la ligne et l'y associe aussitôt (R-17), dans une seule transaction : un
	 * produit créé sans être associé laisserait la ligne à associer et un produit de plus à retrouver.
	 *
	 * `ProductLib::create()` refuse sans lever (une référence déjà prise) : la ligne ne s'écrit qu'après
	 * avoir vérifié qu'il a créé. Le produit créé passe ensuite par le même contrôle qu'un produit choisi
	 * (`Line::properties()`, profil et unité), qu'il ne peut contrôler qu'une fois en base ; refusé, la
	 * transaction défait le produit avec la ligne.
	 */
	public static function createProduct(Line $e, \product\Product $eProduct): void {

		$fw = new \FailWatch();

		\product\Product::model()->beginTransaction();

			// Le document se verrouille avant le produit, comme dans toute écriture d'une ligne : fermé entre-temps
			// par un import, il ne reçoit ni le produit ni l'association
			if(self::acceptLocked(self::lockDocument($e)) === FALSE) {
				\product\Product::model()->commit();
				$fw->validate();
			}

			\product\ProductLib::create($eProduct);

			$fw->validate(onKo: fn() => \product\Product::model()->rollBack());

			$e->build(self::getPropertiesUpdate('product'), ['product' => $eProduct['id']], new \PropertyList('update'));

			$fw->validate(onKo: fn() => \product\Product::model()->rollBack());

			self::associate($e, 'product');

		\product\Product::model()->commit();

	}

	/**
	 * Pré-remplit le produit à créer depuis la ligne (R-17) : son libellé nettoyé de ce qui n'est pas le
	 * produit (`prepareProductName()`), l'unité de la ligne ou celle qu'une commande laisse déduire
	 * (`getProductUnit()`), le prix particulier qu'elle a payé à l'unité, et le taux de TVA qu'elle a
	 * encaissé, quand il désigne un taux de la structure. Le reste suit le profil choisi, comme toute
	 * création. Une ligne de retour, à montant négatif, ne donne pas de prix.
	 */
	public static function prepareProduct(Line $e, \product\Product $eProduct): void {

		self::prepareProductName($e, $eProduct);

		$eProduct['unit'] = $e->isOrder() ? self::getProductUnit($e, $eProduct) : $e['unit'];

		if($e['amountIncludingVat'] > 0 and $e['quantity'] > 0) {
			$eProduct['privatePrice'] = round($e['amountIncludingVat'] / $e['quantity'], 2);
		}

		$vat = DocumentLib::getVat($eProduct['structure'], $e);

		if($vat !== NULL) {
			$eProduct['vat'] = $vat;
		}

	}

	/**
	 * Le nom du produit à créer, tiré du libellé imprimé :
	 * - la mention « bio » en sort et coche le label du produit ;
	 * - ce qui la suit en fin de libellé en sort aussi quand il la suit sur au moins trois libellés du
	 *   document : un magasin qui imprime « AUBERGINE BIO <producteur> » y nomme le producteur, pas le
	 *   produit. Un dernier mot seulement répété ne suffit pas : « Vrac », « Rave » ou « 20g » finissent
	 *   plusieurs libellés d'un même ticket et nomment bien le produit ;
	 * - sur une commande, l'unité qui finit le libellé (« au kg », « pièce ») en sort, `getProductUnit()`
	 *   la lisant ;
	 * - un libellé imprimé en capitales passe en minuscules, sauf sa première lettre, même quand un mot y est
	 *   en minuscules (« PERSIL bouquet ») ; un mot qui mêle les deux (« Pommes de terre ») dit un libellé déjà
	 *   écrit, laissé tel quel.
	 */
	private static function prepareProductName(Line $e, \product\Product $eProduct): void {

		$name = $e['label'];

		$organicTail = '/(?:^|\s)bio\s+(.+)$/iu';

		if(preg_match('/(?:^|\s)bio(?:\s|$)/iu', $name) === 1) {

			$eProduct['organic'] = \product\Product::YES;

			if(preg_match($organicTail, $name, $match) === 1) {

				$tail = MappingLib::normalize($match[1]);

				$labels = array_unique(Line::model()
					->select('label')
					->whereDocument($e['document'])
					->getColumn('label'));

				$labelsWithTail = array_filter($labels, fn(string $label) => (
					preg_match($organicTail, $label, $matchLabel) === 1 and
					MappingLib::normalize($matchLabel[1]) === $tail
				));

				if(count($labelsWithTail) >= 3) {
					$name = mb_substr($name, 0, mb_strlen($name) - mb_strlen($match[1]));
				}

			}

			$name = preg_replace('/(?:^|\s)bio(?=\s|$)/iu', ' ', $name);

		}

		if($e->isOrder()) {
			$name = preg_replace('/\s(?:au\s+)?(?:kg|pièces?)\s*$/iu', ' ', $name);
		}

		$name = trim(preg_replace('/\s+/u', ' ', $name));

		$words = explode(' ', $name);
		$wordsMixed = array_filter($words, fn(string $word) => preg_match('/\p{Lu}/u', $word) === 1 and preg_match('/\p{Ll}/u', $word) === 1);
		$wordsUpper = array_filter($words, fn(string $word) => preg_match('/\p{Lu}/u', $word) === 1);

		if($wordsMixed === [] and $wordsUpper !== []) {
			$name = mb_ucfirst(mb_strtolower($name));
		}

		$eProduct['name'] = $name;

	}

	/**
	 * L'unité du produit à créer depuis une ligne de commande, qui n'imprime souvent pas la sienne : un
	 * état de dépôt-vente donne la quantité et le montant, rarement l'unité.
	 * - une ligne au conditionnement (« 9 pots de 580 g ») compte des pièces, quelle que soit l'unité de
	 *   son contenu ;
	 * - une ligne qui porte son unité la garde ;
	 * - sinon le libellé la nomme (« au kg », « pièce », « botte », « barquette »), ou la quantité la
	 *   laisse déduire : une quantité non entière est pesée, une quantité entière comptée ;
	 * - sans quantité, le produit prend l'unité de son type, celle de la page de création
	 *   (`ProductLib::getDefaultUnit()`).
	 */
	private static function getProductUnit(Line $e, \product\Product $eProduct): \product\Unit {

		if($e['packaging'] !== NULL) {
			$fqn = 'one';
		} else if($e['unit']->notEmpty()) {
			return $e['unit'];
		} else if(preg_match('/(?:^|\s)kg(?:\s|$)/iu', $e['label']) === 1) {
			$fqn = 'kg';
		} else if(preg_match('/(?:^|\s)pièces?(?:\s|$)/iu', $e['label']) === 1) {
			$fqn = 'one';
		} else if(preg_match('/(?:^|\s)bottes?(?:\s|$)/iu', $e['label']) === 1) {
			$fqn = 'bunch';
		} else if(preg_match('/(?:^|\s)barquettes?(?:\s|$)/iu', $e['label']) === 1) {
			$fqn = 'tray';
		} else if($e['quantity'] === NULL) {
			return \product\ProductLib::getDefaultUnit($eProduct['structure'], $eProduct['profile']);
		} else {
			$fqn = (round($e['quantity']) === $e['quantity']) ? 'one' : 'kg';
		}

		return \product\UnitLib::getOneByStructure($eProduct['structure'], $fqn);

	}

	public static function createCollection(Document $eDocument, \Collection $cLine): void {

		Line::model()->beginTransaction();

			foreach($cLine as $eLine) {

				$eLine['document'] = $eDocument;

				parent::create($eLine);

			}

		Line::model()->commit();

	}

	// Les lignes des adhérents d'une feuille AmapJ, effacées ensemble : aucune TVA n'y est à répartir
	public static function deleteByDocuments(\Collection $cDocument): void {

		Line::model()
			->whereDocument('IN', $cDocument)
			->delete();

	}

	public static function deleteByDocument(Document $eDocument): void {

		$cLine = Line::model()
			->select('id')
			->whereDocument($eDocument)
			->getCollection();

		Line::model()->beginTransaction();

			// Le document se vide : aucune ligne ne reste pour recevoir une TVA répartie
			foreach($cLine as $eLine) {
				parent::delete($eLine);
			}

		Line::model()->commit();

	}

}
?>
