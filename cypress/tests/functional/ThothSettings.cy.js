/**
* Copyright (c) 2024-2026 Lepidus Tecnologia
* Copyright (c) 2024-2026 Thoth
* Distributed under the GNU GPL v3. See docs/COPYING.
*/

describe('Thoth settings', function () {
	it('keeps the saved token when saving without a replacement', function () {
		const url = '/index.php/publicknowledge/$$$call$$$/grid/settings/plugins/settings-plugin-grid/manage';
		const query = {verb: 'settings', plugin: 'thothplugin', category: 'generic'};
		cy.login('admin', 'admin', 'publicknowledge');

		cy.request({url, qs: query, log: false}).then(({body}) => {
			expect(body.status).to.eq(true);
			const nodes = Cypress.$(Cypress.$.parseHTML(body.content));
			const form = nodes.find('#thothSettingsForm').addBack('#thothSettingsForm');
			expect(form.find('input[name="token"]').length).to.eq(1);
			expect(form.find('input[name="token"]').val() === '').to.eq(true);
			expect(form.text()).to.include('A token is saved.');

			const input = Object.fromEntries(form.serializeArray().map(({name, value}) => [name, value]));
			cy.request({
				method: 'POST',
				url,
				qs: {...query, save: true},
				form: true,
				body: input,
				log: false,
			}).its('body').then((saved) => {
				expect(saved.status).to.eq(true);
				expect(saved.content).to.eq('');
			});
		});

		cy.request({url, qs: query, log: false}).then(({body}) => {
			expect(body.content).to.include('A token is saved.');
		});
	});
});
