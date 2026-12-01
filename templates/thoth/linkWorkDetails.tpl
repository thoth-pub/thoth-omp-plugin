{**
 * plugins/generic/thoth/templates/thoth/linkWorkDetails.tpl
 *
 * Copyright (c) 2026 Lepidus Tecnologia
 * Copyright (c) 2026 Thoth
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *}

<p>{translate key="plugins.generic.thoth.link.confirm"}</p>
<table class="pkpTable w-full table-fixed">
	<tbody>
		<tr>
			<th scope="row" style="width: 5rem">{translate key="common.title"}</th>
			<td>{$thothLinkCandidate.title|escape}</td>
		</tr>
		<tr>
			<th scope="row">{translate key="common.status"}</th>
			<td>{$thothLinkCandidate.statusLabel|escape}</td>
		</tr>
		<tr>
			<th scope="row">{translate key="plugins.generic.thoth.imprint"}</th>
			<td>{$thothLinkCandidate.imprintName|escape}</td>
		</tr>
		<tr>
			<th scope="row">DOI</th>
			<td>{$thothLinkCandidate.doi|escape}</td>
		</tr>
		{if $thothLinkCandidate.isbns}
			<tr>
				<th scope="row">ISBN</th>
				<td>
					{foreach from=$thothLinkCandidate.isbns item=isbn}
						{$isbn|escape}{if !$isbn@last}, {/if}
					{/foreach}
				</td>
			</tr>
		{/if}
		<tr>
			<th scope="row">{translate key="common.url"}</th>
			<td>
				<a href="{$thothLinkCandidate.url|escape}" target="_blank" rel="noopener noreferrer">
					{$thothLinkCandidate.url|escape}
				</a>
			</td>
		</tr>
	</tbody>
</table>
