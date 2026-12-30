new Lime.Instruction('bank')
	.register('addAllocate', function(index, column, tabs) {

		if(Operation.addColumn(index, column, tabs) === false) {
			return;
		}

		Cashflow.updateNewOperationLine(index);
		Operation.showOrHideDeleteOperation();

	});
