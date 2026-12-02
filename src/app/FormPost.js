import { useRef } from '@wordpress/element';
import { Button, useConfirm } from '../ui';
import { allowNextUnload } from './unload';

/**
 * A real `<form method="post">`, for the actions that must stay plain form
 * posts: File downloads (the consent log CSV, the config snapshot), the Cloud
 * connect redirect, and notice actions handled by an admin-post handler. The
 * browser navigates or downloads; nothing goes through REST.
 *
 * @param {Object}  props
 * @param {string}  props.action     Form action URL.
 * @param {Object}  [props.fields]   Hidden inputs, name => value (nonces included).
 * @param {string}  props.label      Button text.
 * @param {string}  [props.variant]  Button variant.
 * @param {string}  [props.size]     Button size.
 * @param {string}  [props.icon]     Button icon.
 * @param {Object}  [props.confirm]  useConfirm() options; asked before submitting.
 * @param {boolean} [props.disabled] Disable the button.
 * @param {boolean} [props.download] The response is a file and the page stays,
 *                                   so the leave-page guard must not ask.
 */
export default function FormPost( {
	action,
	fields = {},
	label,
	variant = 'secondary',
	size = 'md',
	icon,
	confirm,
	disabled = false,
	download = false,
} ) {
	const form = useRef( null );
	const ask = useConfirm();

	const onSubmit = async ( e ) => {
		if ( ! confirm ) {
			if ( download ) {
				allowNextUnload();
			}
			return; // A plain submit.
		}
		e.preventDefault();
		if ( await ask( confirm ) ) {
			if ( download ) {
				allowNextUnload();
			}
			// form.submit() does not fire onSubmit again, so this cannot loop.
			form.current.submit();
		}
	};

	return (
		<form
			ref={ form }
			method="post"
			action={ action }
			className="cn-form-post"
			onSubmit={ onSubmit }
		>
			{ Object.entries( fields ).map( ( [ name, value ] ) => (
				<input
					key={ name }
					type="hidden"
					name={ name }
					value={ String( value ) }
				/>
			) ) }
			<Button
				type="submit"
				variant={ variant }
				size={ size }
				icon={ icon }
				disabled={ disabled }
			>
				{ label }
			</Button>
		</form>
	);
}
