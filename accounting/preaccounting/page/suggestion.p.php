<?php

new \Page(function($data) {
	\structure\StructureLib::load($data, accounting: TRUE);
	$data->eStructure->validate('canManageAccounting');
})
	->get('/@/preaccounting/suggestion:reconciliate', function($data) {

		$data->cSuggestion = \preaccounting\SuggestionLib::getByIds(GET('ids', 'array'));
		$data->cSuggestionProof = \proof\SuggestionLib::getProposedByIds(GET('proofs', 'array'));

		if($data->cSuggestion->empty() and $data->cSuggestionProof->empty()) {
			throw new FailAction('preaccounting\Suggestion::suggestions.check');
		}

		if($data->cSuggestionProof->notEmpty()) {
			$data->eStructure->validate('canProof');
		}

		throw new ViewAction($data);

	})
	/**
	 * « Rapprocher et enregistrer » sur les justificatifs cochés au livre des recettes : la confirmation montre ce que
	 * chaque ligne écrira, avec le compte que la ligne affichait, ou refuse avant le clic une opération qui ne
	 * s'écrirait pas d'un clic.
	 */
	->get('/@/preaccounting/suggestion:allocate', function($data) {

		$data->eStructure->validate('canProof');

		$data->cSuggestionProof = \proof\SuggestionLib::getProposedByIds(GET('proofs', 'array'));

		if($data->cSuggestionProof->empty()) {
			throw new FailAction('preaccounting\Suggestion::suggestions.check');
		}

		$data->cSuggestionProof->getColumnCollection('proof')->validate('acceptAttach');

		$fw = new FailWatch();

		$data->cSuggestionProof = \proof\WritingLib::checkAtOnceCollection($data->eStructure, $data->cSuggestionProof, GET('account', 'string[]'));

		$fw->validate();

		throw new ViewAction($data);

	})
	/**
	 * Le lot passe en entier ou pas du tout, comme « Rapprocher » : au premier refus, ni rapprochement ni écriture ne
	 * restent, et le message nomme l'opération à décocher. Les lignes s'écrivent dans l'ordre des opérations, mais
	 * chacune verrouille son justificatif avant son opération : deux lots qui se chevauchent peuvent s'interbloquer, et
	 * MySQL annule alors l'un des deux, sans écriture partielle.
	 */
	->post('doAllocateCollection', function($data) {

		$data->eStructure->validate('canProof');

		$cSuggestionProof = \proof\SuggestionLib::getProposedByIds(POST('proofs', 'array'));

		if($cSuggestionProof->empty()) {
			throw new FailAction('preaccounting\Suggestion::suggestions.check');
		}

		$cSuggestionProof->getColumnCollection('proof')->validate('acceptAttach');

		$accounts = POST('account', 'string[]');

		$fw = new FailWatch();

		$cSuggestionProof = \proof\WritingLib::checkAtOnceCollection($data->eStructure, $cSuggestionProof, $accounts);

		$fw->validate();

		\journal\Operation::model()->beginTransaction();

		foreach($cSuggestionProof as $eSuggestion) {

			[$cProofCashflow, $cProofCash, $cProofOperation] = \proof\SuggestionLib::buildLinks(new Collection([$eSuggestion]));

			$fw->validate(onKo: fn() => \journal\Operation::model()->rollBack());

			\proof\ProofLib::attach($cProofCashflow, $cProofCash, $cProofOperation);

			$fw->validate(onKo: fn() => \journal\Operation::model()->rollBack());

			if(\proof\WritingLib::allocateAtOnce($data->eStructure, $eSuggestion['proof'], $eSuggestion, $accounts[$eSuggestion['id']] ?? '') === FALSE) {
				\Fail::log('Proof::allocateCollection.atOnce', [$eSuggestion['cashflow']]);
			}

			$fw->validate(onKo: fn() => \journal\Operation::model()->rollBack());

		}

		\journal\Operation::model()->commit();

		throw new ReloadAction('proof', 'Proof::attachedAllocatedSeveral', ['count' => $cSuggestionProof->count()]);

	})
	/**
	 * La barre de sélection de la page des rapprochements coche des factures (`ids[]`) et des
	 * justificatifs (`proofs[]`) : chaque geste les prend ensemble, la répartition de la page donnant un
	 * seul document par opération et chaque document à une seule opération.
	 */
	->post('doReconciliateCollection', function($data) {

		$cSuggestion = \preaccounting\SuggestionLib::getByIds(POST('ids', 'array'));
		$cSuggestionProof = \proof\SuggestionLib::getProposedByIds(POST('proofs', 'array'));

		if($cSuggestion->empty() and $cSuggestionProof->empty()) {
			throw new FailAction('preaccounting\Suggestion::suggestions.check');
		}

		if($cSuggestion->notEmpty()) {

			\preaccounting\SuggestionLib::preparePaymentRecorded($cSuggestion);

			foreach($cSuggestion as $eSuggestion) {

				if($eSuggestion->acceptPurchaseMethod() === FALSE) {
					throw new FailAction('preaccounting\Suggestion::paymentMethod.purchase');
				}

			}

			$cSuggestion->validate('acceptReconciliate');

			// Une sélection n'a pas de case à cocher : elle est refusée entière, avant le premier rapprochement
			$writingAlerts = \bank\WritingAlertLib::getBankLines($cSuggestion->getColumnCollection('cashflow'));

			if($writingAlerts !== []) {
				throw new FailAction('preaccounting\Suggestion::suggestions.bankLine', [$writingAlerts]);
			}

		}

		if($cSuggestionProof->notEmpty()) {
			$data->eStructure->validate('canProof');
			$cSuggestionProof->getColumnCollection('proof')->validate('acceptAttach');
		}

		$fw = new FailWatch();

		[$cProofCashflow, $cProofCash, $cProofOperation] = \proof\SuggestionLib::buildLinks($cSuggestionProof);

		$fw->validate();

		// Le rattachement passe d'abord : il peut se refuser, un rapprochement de facture non.
		\proof\ProofLib::attach($cProofCashflow, $cProofCash, $cProofOperation);

		$fw->validate();

		$reconciliated = \preaccounting\SuggestionLib::reconciliateCollection($cSuggestion);

		if($reconciliated === 0 and $cSuggestionProof->empty()) {
			throw new ReloadAction();
		}

		// Une opération ou un document qu'une autre personne a traité depuis l'affichage n'est pas rapproché. La sélection
		// se compte sur ce qui a été coché : la proposition d'une facture annulée n'existe plus, et n'est pas relue
		if($reconciliated < count(array_unique(POST('ids', 'array')))) {
			throw new ReloadAction('preaccounting', 'Reconciliation::reconciliatePartial');
		}

		if(\invoicing\OutgoingEventLib::isReconciliationWaitingConnection($cSuggestion)) {
			throw new ReloadAction('preaccounting', 'Reconciliation::reconciliateSeveralWaiting');
		}

		throw new ReloadAction('preaccounting', 'Reconciliation::reconciliateSeveral');

	})
	->post('doIgnoreCollection', function($data) {

		$cSuggestion = \preaccounting\SuggestionLib::getByIds(POST('ids', 'array'));
		$cSuggestionProof = \proof\SuggestionLib::getProposedByIds(POST('proofs', 'array'));

		if($cSuggestion->empty() and $cSuggestionProof->empty()) {
			throw new FailAction('preaccounting\Suggestion::suggestions.check');
		}

		if($cSuggestion->notEmpty()) {
			$cSuggestion->validate('acceptIgnore');
		}

		if($cSuggestionProof->notEmpty()) {
			$data->eStructure->validate('canProof');
			$cSuggestionProof->getColumnCollection('proof')->validate('acceptAttach');
		}

		if($cSuggestion->notEmpty()) {
			\preaccounting\SuggestionLib::ignoreCollection($cSuggestion);
		}

		\proof\SuggestionLib::rejectCollection($cSuggestionProof);

		throw new ReloadAction('preaccounting', 'Reconciliation::ignoredSeveral');

	})
;

new \preaccounting\SuggestionPage(function($data) {
	\structure\StructureLib::load($data, accounting: TRUE);
	$data->eStructure->validate('canManageAccounting');
})
	->doUpdateProperties('doUpdatePaymentMethod', ['paymentMethod'], function($data) {

		\securing\LogLib::createByValues(\securing\LogSetting::EVENT_PREACCOUNTING_SUGGESTION_METHOD, [
			'cashflow' => $data->e['cashflow'],
			'method' => $data->e['paymentMethod'],
		]);

		throw new ReloadAction('preaccounting', 'Suggestion::paymentMethod.updated');

	})
	->write('doIgnore', function($data) {

		$data->e->validate('acceptIgnore');

		preaccounting\SuggestionLib::ignore($data->e);

		\securing\LogLib::createByValues(\securing\LogSetting::EVENT_PREACCOUNTING_SUGGESTION_IGNORE, [
			'cashflow' => $data->e['cashflow'],
		]);

		throw new ReloadAction('preaccounting', 'Reconciliation::ignored');

	})
	->write('doReconciliate', function($data) {

		\preaccounting\SuggestionLib::preparePaymentRecorded(new \Collection([$data->e]));

		if($data->e->acceptPurchaseMethod() === FALSE) {
			throw new FailAction('preaccounting\Suggestion::paymentMethod.purchase');
		}

		$data->e->validate('acceptReconciliate');

		// Le geste n'a pas de case à cocher : le panneau de rapprochement pose la question sur la même pièce
		$writingAlerts = \bank\WritingAlertLib::getBankLines(new Collection([$data->e['cashflow']['id'] => $data->e['cashflow']]));

		if($writingAlerts !== []) {
			throw new FailAction('preaccounting\Suggestion::bankLine', [$data->e, $writingAlerts[0]['eOperation']]);
		}

		// Relue sous verrou, la proposition a pu être rapprochée ou changer de mode depuis la lecture de la page
		if(\preaccounting\SuggestionLib::reconciliate($data->e) === FALSE) {
			throw new ReloadAction();
		}

		if(\invoicing\OutgoingEventLib::isReconciliationWaitingConnection(new \Collection([$data->e]))) {
			throw new ReloadAction('invoicing', 'Event::cashedWaiting');
		}

		throw new ReloadAction('preaccounting', 'Reconciliation::reconciliate');

	});
