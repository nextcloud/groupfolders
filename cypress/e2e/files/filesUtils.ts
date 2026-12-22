/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

export const getRowForFileId = (fileid: number) => cy.get(`[data-cy-files-list-row-fileid="${fileid}"]`)
export const getRowForFile = (filename: string) => cy.get(`[data-cy-files-list-row-name="${CSS.escape(filename)}"]`)

export const getActionsForFileId = (fileid: number) => getRowForFileId(fileid).find('[data-cy-files-list-row-actions]')
export const getActionsForFile = (filename: string) => getRowForFile(filename).find('[data-cy-files-list-row-actions]')

export const getActionButtonForFileId = (fileid: number) => getActionsForFileId(fileid).findByRole('button', { name: 'Actions' })
export const getActionButtonForFile = (filename: string) => getActionsForFile(filename).findByRole('button', { name: 'Actions' })

const triggerActionInMenu = (getActionButton: () => Cypress.Chainable<JQuery<HTMLElement>>, actionId: string) => {
	getActionButton().scrollIntoView()
	// The actions of a row that just (re-)rendered can still be mounting, so a
	// click can be a no-op: click until the menu is open, but never while it is
	// open as that would close it again
	cy.waitUntil(() => getActionButton().then(($button) => {
		const menuId = $button.attr('aria-controls')
		if (menuId && Cypress.$(`#${CSS.escape(menuId)}`).is(':visible')) {
			return true
		}
		// force to avoid issues with overlaying file list header
		return cy.wrap($button).click({ force: true }).then(() => false)
	}), { interval: 1000, timeout: 20000 })
	// Look the action up in the menu of this button only, as the menu of a row
	// that re-rendered can still be in the document
	getActionButton().invoke('attr', 'aria-controls').then((menuId) => {
		cy.get(`#${CSS.escape(String(menuId))}`)
			.find(`[data-cy-files-list-row-action="${CSS.escape(actionId)}"]`)
			.find('button')
			.should('be.visible')
			.click()
	})
}

export const triggerActionForFileId = (fileid: number, actionId: string) => {
	triggerActionInMenu(() => getActionButtonForFileId(fileid), actionId)
}
export const triggerActionForFile = (filename: string, actionId: string) => {
	triggerActionInMenu(() => getActionButtonForFile(filename), actionId)
}

export const triggerInlineActionForFileId = (fileid: number, actionId: string) => {
	getActionsForFileId(fileid).find(`button[data-cy-files-list-row-action="${CSS.escape(actionId)}"]`).should('exist').click()
}
export const triggerInlineActionForFile = (filename: string, actionId: string) => {
	getActionsForFile(filename).get(`button[data-cy-files-list-row-action="${CSS.escape(actionId)}"]`).should('exist').click()
}

export const selectAllFiles = () => {
	cy.get('[data-cy-files-list-selection-checkbox]')
		.findByRole('checkbox', { checked: false })
		.click({ force: true })
}
export const deselectAllFiles = () => {
	cy.get('[data-cy-files-list-selection-checkbox]')
		.findByRole('checkbox', { checked: true })
		.click({ force: true })
}

export const selectRowForFile = (filename: string, options: Partial<Cypress.ClickOptions> = {}) => {
	getRowForFile(filename)
		.find('[data-cy-files-list-row-checkbox]')
		.findByRole('checkbox')
		// don't use click to avoid triggering side effects events
		.trigger('change', { ...options, force: true })
		.should('be.checked')
	cy.get('[data-cy-files-list-selection-checkbox]').findByRole('checkbox').should('satisfy', (elements) => {
		return elements.length === 1 && (elements[0].checked === true || elements[0].indeterminate === true)
	})

}

export const triggerSelectionAction = (actionId: string) => {
	cy.get(`button[data-cy-files-list-selection-action="${CSS.escape(actionId)}"]`).should('exist').click()
}

export const moveFile = (fileName: string, dirPath: string) => {
	getRowForFile(fileName).should('be.visible')
	triggerActionForFile(fileName, 'move-copy')

	cy.get('.file-picker').within(() => {
		// intercept the copy so we can wait for it
		cy.intercept({ method: 'MOVE', times: 1, url: /\/(remote|public)\.php\/dav\/files\// }).as('moveFile')

		if (dirPath === '/') {
			// select home folder
			cy.get('.breadcrumb')
				.findByRole('button', { name: 'All files' })
				.should('be.visible')
				.click()
			// click move
			cy.contains('button', 'Move').should('be.visible').click()
		} else if (dirPath === '.') {
			// click move
			cy.contains('button', 'Copy').should('be.visible').click()
		} else {
			const directories = dirPath.split('/')
			directories.forEach((directory) => {
				// select the folder
				if (directory === '') {
					cy.get('.breadcrumb')
						.findByRole('button', { name: 'All files' })
						.should('be.visible')
						.click()
				} else {
					cy.get(`[data-filename="${directory}"]`).should('be.visible').click()
				}
			})

			// click move
			cy.contains('button', `Move to ${directories.at(-1)}`).should('be.visible').click()
		}

		cy.wait('@moveFile')
	})
}

export const copyFile = (fileName: string, dirPath: string) => {
	getRowForFile(fileName).should('be.visible')
	triggerActionForFile(fileName, 'move-copy')

	cy.get('.file-picker').within(() => {
		// intercept the copy so we can wait for it
		cy.intercept({ method: 'COPY', times: 1, url: /\/(remote|public)\.php\/dav\/files\// }).as('copyFile')

		if (dirPath === '/') {
			// select home folder
			cy.get('.breadcrumb')
				.findByRole('button', { name: 'All files' })
				.should('be.visible')
				.click()
			// click copy
			cy.contains('button', 'Copy').should('be.visible').click()
		} else if (dirPath === '.') {
			// click copy
			cy.contains('button', 'Copy').should('be.visible').click()
		} else {
			const directories = dirPath.split('/')
			directories.forEach((directory) => {
				// select the folder
				if (directory === '') {
					cy.get('.breadcrumb')
						.findByRole('button', { name: 'All files' })
						.should('be.visible')
						.click()
				} else {
					cy.get(`[data-filename="${CSS.escape(directory)}"]`).should('be.visible').click()
				}
			})

			// click copy
			cy.contains('button', `Copy to ${directories.at(-1)}`).should('be.visible').click()
		}

		cy.wait('@copyFile')
	})
}

export const renameFile = (fileName: string, newFileName: string) => {
	getRowForFile(fileName)
	triggerActionForFile(fileName, 'rename')

	// intercept the move so we can wait for it
	cy.intercept({ method: 'MOVE', times: 1, url: /\/(remote|public)\.php\/dav\/files\// }).as('moveFile')

	getRowForFile(fileName).find('[data-cy-files-list-row-name] input').clear()
	getRowForFile(fileName).find('[data-cy-files-list-row-name] input').type(`${newFileName}{enter}`)

	cy.wait('@moveFile')
}

export const createShare = (fileName: string, username: string) => {
	openSharingPanel(fileName)

	cy.get('#app-sidebar-vue').within(() => {
		cy.intercept({ times: 1, method: 'GET', url: `**/apps/files_sharing/api/v1/sharees?*&search=${username}&*` }).as('userSearch')
		cy.findByRole('combobox', { name: /Search for internal recipients/i })
			.type(`{selectAll}${username}`)
		cy.wait('@userSearch')
	})

	cy.get(`[user="${username}"]`).click()

	cy.intercept({ times: 1, method: 'POST', url: '/ocs/v2.php/apps/files_sharing/api/v1/shares' }).as('saveShare')
	cy.get('[data-cy-files-sharing-share-editor-action="save"]').click({ scrollBehavior: 'nearest' })
	cy.wait('@saveShare')
}

export const openSharingPanel = (fileName: string) => {
	triggerActionForFile(fileName, 'details')

	cy.get('#app-sidebar-vue')
		.get('[aria-controls="tab-sharing"]')
		.click()
}

export const navigateToFolder = (dirPath: string) => {
	const directories = dirPath.split('/')
	directories.forEach((directory) => {
		getRowForFile(directory).should('be.visible').find('[data-cy-files-list-row-name-link]').click({ force: true })
	})

}

/**
 * Close the sidebar
 */
export function closeSidebar() {
	// {force: true} as it might be hidden behind toasts
	cy.get('[data-cy-sidebar] .app-sidebar__close')
		.click({ force: true })
	cy.get('[data-cy-sidebar]')
		.should('not.be.visible')
	// eslint-disable-next-line cypress/no-unnecessary-waiting -- wait for the animation to finish
	cy.wait(500)
	cy.url()
		.should('not.contain', 'opendetails')
}

export const clickOnBreadcrumbs = (label: string) => {
	cy.intercept({ method: 'PROPFIND', times: 1, url: /\/remote.php\/dav\// }).as('propfind')
	cy.get('[data-cy-files-content-breadcrumbs]').contains(label).click()
	cy.wait('@propfind')
}

export const createFolder = (folderName: string) => {
	cy.intercept({ method: 'MKCOL', times: 1, url: /\/remote.php\/dav\/files\// }).as('createFolder')

	// TODO: replace by proper data-cy selectors
	cy.get('[data-cy-upload-picker] .action-item__menutoggle').first().click()
	cy.contains('.upload-picker__menu-entry button', 'New folder').click()
	cy.get('[data-cy-files-new-node-dialog]').should('be.visible')
	cy.get('[data-cy-files-new-node-dialog-input]').type(`{selectall}${folderName}`)
	cy.get('[data-cy-files-new-node-dialog-submit]').click()

	cy.wait('@createFolder')

	getRowForFile(folderName).should('be.visible')
}

/**
 * Check validity of an input element
 * @param validity The expected validity message (empty string means it is valid)
 * @example
 * ```js
 * cy.findByRole('textbox')
 *     .should(haveValidity(/must not be empty/i))
 * ```
 */
export const haveValidity = (validity: string | RegExp) => {
	if (typeof validity === 'string') {
		return (el: JQuery<HTMLElement>) => expect((el.get(0) as HTMLInputElement).validationMessage).to.equal(validity)
	}
	return (el: JQuery<HTMLElement>) => expect((el.get(0) as HTMLInputElement).validationMessage).to.match(validity)
}
