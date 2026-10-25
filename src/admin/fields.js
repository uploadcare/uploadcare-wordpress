import { Card, CardBody, CardHeader } from '@wordpress/components';

export function Section( { title, description, children, footer } ) {
	return (
		<Card className="uploadcare-section" size="medium">
			{ title && (
				<CardHeader>
					<div>
						<h2 className="uploadcare-section__title">{ title }</h2>
						{ description && (
							<p className="uploadcare-section__desc">
								{ description }
							</p>
						) }
					</div>
				</CardHeader>
			) }
			<CardBody className="uploadcare-section__body">
				{ children }
			</CardBody>
			{ footer && (
				<CardBody className="uploadcare-section__footer">
					{ footer }
				</CardBody>
			) }
		</Card>
	);
}

export function Grid( { children } ) {
	return <div className="uploadcare-grid">{ children }</div>;
}
