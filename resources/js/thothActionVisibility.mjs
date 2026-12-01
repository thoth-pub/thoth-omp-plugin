export function getThothActionVisibility({
	hasWorkLink,
	workStatus,
	statusRequestCompleted,
	workNotFound,
	fetchError,
	isPublished,
	isCurrentPublication,
}) {
	const canShowLinkedWorkActions =
		hasWorkLink &&
		statusRequestCompleted &&
		Boolean(workStatus) &&
		!workNotFound &&
		!fetchError;

	return {
		view: canShowLinkedWorkActions,
		unlink:
			hasWorkLink && statusRequestCompleted && workNotFound && !fetchError,
		update: canShowLinkedWorkActions && (!isPublished || isCurrentPublication),
		register: !hasWorkLink,
	};
}
