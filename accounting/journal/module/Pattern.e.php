<?php
namespace journal;

class Pattern extends PatternElement {

	public function canRead(): bool {
		return \structure\Structure::getConnected()->canObserveAccounting();
	}

	public function canWrite(): bool {
		return \structure\Structure::getConnected()->canManageAccounting();
	}

	public static function getSelection(): array {

		return parent::getSelection() + [
			'cPatternLine' => PatternLineLib::delegateByPattern(),
			'cPatternThirdParty' => PatternThirdPartyLib::delegateByPattern(),
		];

	}

	public static function properties(\PropertyList $l): void {

		// Les deux listes se lisent dans les champs que l'écran poste, `thirdParty[]` et `lineId[]`, que l'API remplit aussi.
		// Leurs identifiants se jugent avant la conversion en nombre, qui lirait `true` comme 1 et « 5abc » comme 5.
		$l->property('thirdPartiesList')
			->addAfterCast('ids', function(mixed $value, \PropertyList $l): bool {

				$ids = $l->input['thirdParty'] ?? [];

				return (is_array($ids) and array_all($ids, fn(mixed $id): bool => \Filter::check('serial32', $id)));

			})
			->replaceCheck(function(mixed $value, \PropertyList $l): bool {

				$cPatternThirdParty = \journal\PatternThirdPartyLib::buildFromInput($this, $l->input);

				if($cPatternThirdParty->count() > \journal\JournalSetting::PATTERN_THIRD_PARTY_MAX) {

					Pattern::fail('thirdParty.tooMany', ['max' => \journal\JournalSetting::PATTERN_THIRD_PARTY_MAX]);

					return TRUE;

				}

				$this['cPatternThirdPartyBuilt'] = $cPatternThirdParty;

				return TRUE;

			});

		$l->property('privateShare')
			->addAfterCheck('autoLiquidation', function(?float $privateShare, \PropertyList $l): bool {

				// La règle vit dans PatternLib::checkPrivateShare(), que seul le contrôle de linesList
				// atteint : une écriture qui pose la part privée sans renvoyer les lignes ne la traverse
				// pas. Les lignes se relisent alors en base, une trame neuve n'en portant aucune.
				if($privateShare === NULL or $l->isBuilt('linesList') or $this->exists() === FALSE) {
					return TRUE;
				}

				// La part privée n'est posée sur $this qu'après ce contrôle, et checkPrivateShare() ne lit
				// de l'élément que cette propriété. Elle lève elle-même ses deux refus.
				\journal\PatternLib::checkPrivateShare(
					\journal\PatternLib::getLines($this),
					new Pattern(['privateShare' => $privateShare])
				);

				return TRUE;

			});

		$l->property('privateAccountNumber')
			->addAfterCheck('missing', function(?string $privateAccountNumber, \PropertyList $l): bool {

				if($l->isBuilt('privateShare') === FALSE or $this['privateShare'] === NULL) {
					return TRUE;
				}

				return ($privateAccountNumber !== NULL);

			})
			->addAfterCheck('unexpected', function(?string $privateAccountNumber, \PropertyList $l): bool {

				if($l->isBuilt('privateShare') === FALSE or $this['privateShare'] !== NULL) {
					return TRUE;
				}

				return ($privateAccountNumber === NULL);

			})
			->addAfterCheck('notExists', function(?string $privateAccountNumber): bool {

				if($privateAccountNumber === NULL) {
					return TRUE;
				}

				return \account\AccountLib::askByClass($privateAccountNumber)->notEmpty();

			});

		$l->property('privateAccountLabel')
			->addAfterCheck('inconsistency', function(?string &$privateAccountLabel, \PropertyList $l): bool {

				if($l->isBuilt('privateAccountNumber') === FALSE) {
					return TRUE;
				}

				if($this['privateAccountNumber'] === NULL) {
					return ($privateAccountLabel === NULL);
				}

				if($privateAccountLabel === NULL) {
					return FALSE;
				}

				$privateAccountLabel = \account\AccountLabelLib::pad($privateAccountLabel);

				return \account\AccountLabelLib::isFromClass($privateAccountLabel, $this['privateAccountNumber']);

			});

		$l->property('linesList')
			// Une ligne neuve n'a pas d'identifiant : l'écran le poste vide, l'API y met 0
			->addAfterCast('ids', fn(mixed $value, \PropertyList $l): bool => array_all(
				(array)($l->input['lineId'] ?? []),
				fn(mixed $id): bool => ($id === '' or \Filter::check('serial32', $id))
			))
			->replaceCheck(function(mixed $value, \PropertyList $l): bool {

				$fw = new \FailWatch();

				$this['cPatternLineBuilt'] = \journal\PatternLineLib::buildFromInput($this, $l->input, origin: $l->origin);

				if($fw->ok()) {
					\journal\PatternLib::checkLines($this['cPatternLineBuilt'], $this);
				}

				return TRUE;

			});

	}

}
?>
