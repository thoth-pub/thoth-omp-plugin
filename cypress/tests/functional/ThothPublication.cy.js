/**
 * Copyright (c) 2024-2026 Lepidus Tecnologia
 * Copyright (c) 2024-2026 Thoth
 * Distributed under the GNU GPL v3. See docs/COPYING.
 */
import {seedDraftBook, readBookState} from '../../support/thoth';

describe('Publishing in OMP with Thoth enabled', function () {
	beforeEach(function () {
		seedDraftBook().as('book');
	});

	it('publishes the monograph without registering it in Thoth', function () {
		readBookState(this.book.key).its('workId').should('be.null');
		cy.login('admin', 'admin', 'publicknowledge');
		cy.visit(`/index.php/publicknowledge/workflow/access/${this.book.submissionId}`);
		cy.get('#publication-button').click();
		cy.get('.pkpPublication').should('be.visible');

		// The publication dialog is specific to OMP.
		cy.get('.pkpPublication').contains('button', /^\s*Publish\s*$/).click();
		cy.get('.pkpWorkflow__publishModal').should('be.visible').within(() => {
			cy.get('input[name="registerConfirmation"]').should('not.exist');
			cy.intercept('POST', `**/publications/${this.book.publicationId}/publish`).as('publish');
			cy.contains('button', /^\s*Publish\s*$/).click();
		});
		cy.wait('@publish').its('response.statusCode').should('eq', 200);
		cy.get('.pkpWorkflow__publishModal').should('not.exist');
		cy.get('.pkpPublication__thoth').contains('a', 'Register').should('be.visible');
		readBookState(this.book.key).its('workId').should('be.null');
		readBookState(this.book.key).its('status').should('eq', 3);
	});
});
