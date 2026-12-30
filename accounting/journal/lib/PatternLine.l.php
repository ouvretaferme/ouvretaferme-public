<?php
namespace journal;

class PatternLineLib extends PatternLineCrud {

	/** Ce qu'une ligne dit de la TVA, que ni l'écran ni l'API ne changent dans une structure sans TVA. */
	private const PROPERTIES_VAT = ['vatRate', 'vatCoefficient', 'vatRule'];

	public static function getPropertiesCreate(?string $origin = NULL): array {
		return ['pattern', 'position', 'accountNumber', 'accountLabel', 'description', 'type', 'amountMode', 'amountValue', 'amountFixed', 'vatRate', 'vatCoefficient', 'vatRule'];
	}

	public static function getPropertiesUpdate(?string $origin = NULL): array {
		return ['position', 'accountNumber', 'accountLabel', 'description', 'type', 'amountMode', 'amountValue', 'amountFixed', 'vatRate', 'vatCoefficient', 'vatRule'];
	}

	public static function buildFromInput(\journal\Pattern $ePattern, array $input, ?bool $hasVat = NULL, ?string $origin = NULL): \Collection {

		$hasVat ??= \journal\PatternLib::hasVat();

		$ignored = ['position'];

		// Un champ absent du POST n'est pas un champ non construit : le framework le lit à NULL et
		// l'écrit sur l'élément existant. L'écran ne montrant pas la TVA sur une structure non
		// assujettie, la construire effacerait les taux que l'arbitrage veut conserver en base.
		if($hasVat === FALSE) {
			$ignored = array_merge($ignored, self::PROPERTIES_VAT);
		}

		$properties = array_values(array_diff(self::getPropertiesUpdate(), $ignored));

		$cPatternLineExisting = \journal\PatternLib::getLines($ePattern);
		$cPatternLine = new \Collection();

		$position = 0;
		$idsSeen = [];

		foreach(($input['lineId'] ?? []) as $index => $lineId) {

			$id = (int)$lineId;

			if($id > 0 and in_array($id, $idsSeen)) {

				\journal\Pattern::fail('linesDuplicate', wrapper: 'patternLines');

				return new \Collection();

			}

			$ePatternLine = $cPatternLineExisting->offsetExists($id) ? $cPatternLineExisting[$id] : new PatternLine(['pattern' => $ePattern]);

			$accountBefore = $ePatternLine['accountNumber'] ?? NULL;

			$ePatternLine['position'] = $position;

			$l = new \PropertyList('update');
			$ePatternLine->buildIndex($properties, $input, $index, $l);

			// Une ligne neuve n'a aucune de ces clés puisqu'elles ne sont pas construites : les
			// contrôles qui les lisent ensuite (checkVatComplement, checkVatRate, checkPrivateShare)
			// lèveraient un warning, et en dev il part dans la réponse ajax. Une ligne existante,
			// elle, les porte déjà et n'est pas touchée.
			foreach(array_diff(self::getPropertiesUpdate(), $properties, ['position']) as $property) {

				if($ePatternLine->offsetExists($property) === FALSE) {
					$ePatternLine[$property] = NULL;
				}

			}

			// Le taux survit à l'écran qui ne le montre plus, mais pas au compte qu'il concernait :
			// conservé sur un compte qui n'accepte aucune TVA, il rendrait la trame fausse le jour où
			// la structure redevient assujettie, et les contrôles de cohérence ne tournent plus ici.
			if(
				$hasVat === FALSE
				and $accountBefore !== NULL
				and $ePatternLine['accountNumber'] !== $accountBefore
			) {

				foreach(self::PROPERTIES_VAT as $property) {
					$ePatternLine[$property] = NULL;
				}

			}

			if($hasVat === FALSE and $origin === 'api') {
				self::checkVatInput($ePatternLine, $input, $index);
			}

			if($l->isBuilt($properties) === FALSE) {
				continue;
			}

			$idsSeen[] = $id;
			$cPatternLine[] = $ePatternLine;
			$position++;

		}

		return $cPatternLine;

	}

	/**
	 * Sans TVA, buildFromInput() ne lit pas les valeurs de TVA envoyées. Sous une clé d'API, celle qui n'est pas la
	 * valeur que la ligne va écrire est donc refusée sous `propriete.unavailable`, la route répondant sinon 2xx avec
	 * une autre valeur. Une valeur nulle passe, un corps complet portant chaque clé de la ligne.
	 *
	 * La ligne écrit ce qu'elle porte déjà, et rien quand elle est neuve ou que son compte change : une trame lue se
	 * renvoie telle quelle, un taux ne passe pas d'un compte à l'autre.
	 */
	private static function checkVatInput(PatternLine $ePatternLine, array $input, int $index): void {

		foreach(self::PROPERTIES_VAT as $property) {

			$value = $input[$property][$index];

			// Comme dans build(), une chaine vide vaut null, et un nombre écrit en texte se lit comme un nombre
			PatternLine::model()->cast($property, $value);

			if($value !== NULL and \ModuleApi::isSameValue($value, $ePatternLine[$property]) === FALSE) {
				PatternLine::fail($property.'.unavailable', ['line' => $index + 1]);
			}

		}

	}

	public static function delegateByPattern(): PatternLineModel {

		return PatternLine::model()
			->select(PatternLine::getSelection())
			->sort(['position' => SORT_ASC])
			->delegateCollection('pattern');

	}

}
?>
