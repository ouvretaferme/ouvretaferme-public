<?php
namespace trial;

class TrialSetting extends \Settings {

	// Les plafonds d'un essai, note globale comprise pour les critères : 30 × 15 fait déjà 450 cases
	// à saisir pour chaque participant.
	const VARIETIES_MAX = 30;
	const CRITERIA_MAX = 15;

	// Les fermes qui ont répondu sur une case avant qu'un participant en lise la moyenne (décidé le
	// 2026-12-23) : à deux, retirer sa propre réponse donnerait celle de l'autre.
	const FLOOR = 3;

	// Les financeurs d'un essai, sur sa Présentation et sa page publique (décidé le 2026-12-16).
	const FUNDERS_MAX = 12;

	// Les essais en cours que la tuile du tableau de bord d'un groupe nomme, son chiffre les comptant tous.
	const DASHBOARD_MAX = 5;

	// Ce que rend une recherche d'espèce ou de variété : fixé ici, jamais posté.
	const QUERY_LIMIT = 10;

	// Les espèces qu'un essai peut porter : légumes et fruitiers, sans la vigne, qui relève aussi de l'arboriculture.
	// La recherche les passe au référentiel, `Trial::acceptPlant()` les relit à l'écriture. Les petits fruits, la
	// fraise comprise, restent dehors : le référentiel les range sous l'atelier `petit-fruit`, qui n'est pas dans la liste.
	const PLANT_PRODUCTIONS = ['maraichage', 'legume', 'arboriculture'];
	const PLANT_EXCLUDED = ['vigne'];

	// Les fruits à pépins et à noyau, par leur clé au référentiel : chaque famille reçoit ses critères
	// en plus de ceux de tous les arbres fruitiers (`getCriteriaProposed()`).
	const PLANT_POME = ['pomme', 'poire', 'coing'];
	const PLANT_STONE = ['abricot', 'cerise', 'mirabelle', 'peche', 'prune'];

	// Les bornes de l'objet et du message d'une relance de l'équipe : aucune colonne ne les porte, ces
	// deux textes ne valent que pour l'envoi et ne s'écrivent nulle part.
	const REMINDER_SUBJECT_MAX = 100;
	const REMINDER_MESSAGE_MAX = 1000;

	// Les saisons qu'un essai peut porter : un essai se prépare pour l'année qui vient et se reprend
	// jusqu'à cinq ans en arrière.
	public static function getSeasons(): array {

		$year = \Clock::year();

		return range($year + 1, $year - 5);

	}

	// Le nom sous lequel `Criterion::isSugar()` reconnaît le taux de sucre proposé.
	public static function getSugarName(): string {
		return s("Taux de sucre");
	}

	/**
	 * Les critères qu'un essai d'arbres fruitiers propose de cocher, sous une clé stable : ceux de tous
	 * les arbres fruitiers, puis ceux des fruits à pépins ou à noyau. Un légume n'en a aucun. Une
	 * méthode et non une constante : les noms se traduisent.
	 *
	 * Une note de symptômes se lit de 1, aucun symptôme, à 5 ; le gel et l'éclatement des fruits se
	 * notent ainsi, pour que la synthèse range d'abord la variété la moins touchée.
	 *
	 * @return array<string, array{group: string, name: string, type: string, unit: ?string, yieldBasis: ?string, choices: list<string>, hasNote: bool, hasPhotos: bool}>
	 */
	public static function getCriteriaProposed(\reference\Plant $ePlant): array {

		$ePlant->expects(['fqn']);

		if($ePlant->hasProduction(['arboriculture', 'vigne']) === FALSE) {
			return [];
		}

		$criterion = fn(string $group, string $name, string $type, ?string $unit = NULL, ?string $yieldBasis = NULL, array $choices = [], bool $hasNote = FALSE, bool $hasPhotos = FALSE) => [
			'group' => $group,
			'name' => $name,
			'type' => $type,
			'unit' => $unit,
			'yieldBasis' => $yieldBasis,
			'choices' => $choices,
			'hasNote' => $hasNote,
			'hasPhotos' => $hasPhotos,
		];

		$criteria = [
			'yield' => $criterion('tree', s("Rendement"), Criterion::YIELD, yieldBasis: Criterion::PLANT),
			'fruits' => $criterion('tree', s("Nombre de fruits par arbre"), Criterion::NUMBER, unit: s("fruits")),
			'bloom' => $criterion('tree', s("Date de pleine floraison"), Criterion::DATE),
			'harvest' => $criterion('tree', s("Date de récolte"), Criterion::DATE),
			'bearing' => $criterion('tree', s("Mise à fruit"), Criterion::CHOICE_SINGLE, choices: [s("L'année de plantation"), s("1 an après"), s("2 ans après"), s("3 ans après"), s("4 ans après ou plus")]),
			'bloomAbundance' => $criterion('tree', s("Abondance de la floraison"), Criterion::RATING),
			'vigour' => $criterion('tree', s("Vigueur"), Criterion::CHOICE_SINGLE, choices: [s("Faible"), s("Moyenne"), s("Forte")]),
			'habit' => $criterion('tree', s("Port de l'arbre"), Criterion::CHOICE_SINGLE, choices: [s("Dressé"), s("Étalé"), s("Retombant")]),
			'frost' => $criterion('tree', s("Dégâts de gel"), Criterion::SYMPTOM),
			'size' => $criterion('tree', s("Calibre"), Criterion::NUMBER, unit: s("g par fruit")),
			'taste' => $criterion('tree', s("Qualité gustative"), Criterion::RATING),
			'look' => $criterion('tree', s("Aspect du fruit"), Criterion::RATING),
			'sugar' => $criterion('tree', self::getSugarName(), Criterion::NUMBER, unit: s("°Brix"), hasNote: TRUE),
			'firmness' => $criterion('tree', s("Fermeté"), Criterion::RATING),
			'storage' => $criterion('tree', s("Conservation après récolte"), Criterion::RATING),
			'photos' => $criterion('tree', s("Photos"), Criterion::PHOTO),
		];

		if(in_array($ePlant['fqn'], self::PLANT_POME, TRUE)) {

			$criteria += [
				'scab' => $criterion('pome', s("Tavelure"), Criterion::SYMPTOM, hasNote: TRUE, hasPhotos: TRUE),
				'powderyMildew' => $criterion('pome', s("Oïdium"), Criterion::SYMPTOM, hasNote: TRUE, hasPhotos: TRUE),
				'rosyAphid' => $criterion('pome', s("Puceron cendré"), Criterion::SYMPTOM, hasNote: TRUE, hasPhotos: TRUE),
				'codlingMoth' => $criterion('pome', s("Carpocapse"), Criterion::SYMPTOM),
				'canker' => $criterion('pome', s("Chancre"), Criterion::SYMPTOM, hasNote: TRUE, hasPhotos: TRUE),
				'fireBlight' => $criterion('pome', s("Feu bactérien"), Criterion::SYMPTOM, hasPhotos: TRUE),
			];

		} else if(in_array($ePlant['fqn'], self::PLANT_STONE, TRUE)) {

			$criteria += [
				'brownRot' => $criterion('stone', s("Moniliose"), Criterion::SYMPTOM, hasNote: TRUE, hasPhotos: TRUE),
				'leafCurl' => $criterion('stone', s("Cloque"), Criterion::SYMPTOM, hasNote: TRUE, hasPhotos: TRUE),
				'bacterialCanker' => $criterion('stone', s("Chancre bactérien"), Criterion::SYMPTOM, hasNote: TRUE, hasPhotos: TRUE),
				'shotHole' => $criterion('stone', s("Maladie criblée"), Criterion::SYMPTOM, hasNote: TRUE, hasPhotos: TRUE),
				'aphids' => $criterion('stone', s("Pucerons"), Criterion::SYMPTOM),
				'cracking' => $criterion('stone', s("Éclatement des fruits"), Criterion::SYMPTOM),
				'stone' => $criterion('stone', s("Détachement du noyau"), Criterion::CHOICE_SINGLE, choices: [s("Facilement"), s("Moyennement"), s("Difficilement")]),
			];

		}

		return $criteria;

	}

}
?>
