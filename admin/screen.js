/**
 * ZestCart → Plugins / Themes, from the Add-on Manager: our own add-ons and themes, installed in
 * one click. Free ones download with a free account's key; paid ones need Pro. Every package is
 * checked (size, SHA-256, signature) on the server before it's installed.
 *
 * Plain JavaScript on window.zestcart's UI kit, no build step. ZestCart shows this screen on its
 * Plugins and Themes pages when it's registered (key addon-manager/market).
 */
( function () {
	const { element, ui, api: zcApi, screens } = window.zestcart;
	const {
		createElement: h,
		Fragment,
		useEffect,
		useMemo,
		useState,
	} = element;
	const {
		Badge,
		Button,
		Card,
		EmptyState,
		Icon,
		Modal,
		PageHeader,
		Tabs,
		TextInput,
		Toggle,
		useToast,
	} = ui;
	const { __, _n, sprintf } = window.wp.i18n;
	const api = zcApi.fetch;
	const locale = () =>
		window.zestcart.locale || document.documentElement.lang || undefined;
	const fmtDate = ( iso ) =>
		iso
			? new Date( iso ).toLocaleDateString( locale(), {
					day: 'numeric',
					month: 'short',
					year: 'numeric',
			  } )
			: '';
	const licenceLine = ( l ) =>
		[
			l.plan !== l.name ? l.plan : '',
			l.expires_at
				? sprintf(
						/* translators: %s: date. */ __(
							'renews or ends %s',
							'zestcart-addon-manager'
						),
						fmtDate( l.expires_at )
				  )
				: '',
			l.sites
				? l.sites.max
					? sprintf(
							/* translators: 1: sites in use, 2: sites allowed. */ _n(
								'%1$s of %2$s site',
								'%1$s of %2$s sites',
								l.sites.max,
								'zestcart-addon-manager'
							),
							l.sites.used,
							l.sites.max
					  )
					: __( 'Unlimited sites', 'zestcart-addon-manager' )
				: '',
		]
			.filter( Boolean )
			.join( ' · ' );
	function LicencesCard( { licences, connection, account, screen, onChange } ) {
		const toast = useToast();
		const [ key, setKey ] = useState( '' );
		const [ adding, setAdding ] = useState( false );
		const [ busy, setBusy ] = useState( '' );
		const [ error, setError ] = useState( '' );
		const run = async ( name, fn ) => {
			setBusy( name );
			try {
				await fn();
			} catch ( e ) {
				toast( { title: e.message, tone: 'danger' } );
			} finally {
				setBusy( '' );
			}
		};
		const connect = () =>
			run( 'connect', async () => {
				const d = await api( '/market/connect', {
					method: 'POST',
					data: { screen },
				} );
				window.location.assign( d.url );
			} );
		const sync = () =>
			run( 'sync', async () => {
				const d = await api( '/market/sync', { method: 'POST' } );
				onChange( d );
				toast( { title: d.message } );
			} );
		const disconnect = () =>
			run( 'disconnect', async () => {
				onChange(
					await api( '/market/connection', { method: 'DELETE' } )
				);
				toast( {
					title: __(
						'Disconnected. Your keys stay on this site.',
						'zestcart-addon-manager'
					),
				} );
			} );
		const save = async () => {
			setBusy( 'save' );
			setError( '' );
			try {
				onChange(
					await api( '/market/licence', {
						method: 'PUT',
						data: { key },
					} )
				);
				setKey( '' );
				setAdding( false );
				toast( {
					title: __(
						'Licence added to this site',
						'zestcart-addon-manager'
					),
				} );
			} catch ( e ) {
				setError( e.message );
			} finally {
				setBusy( '' );
			}
		};
		const remove = ( l ) => {
			// eslint-disable-next-line no-alert
			if (
				! window.confirm(
					__(
						'Remove this licence from this site? What it installed keeps working, but won’t update until you add a licence for it again.',
						'zestcart-addon-manager'
					)
				)
			) {
				return;
			}
			run( `remove:${ l.id }`, async () => {
				onChange(
					await api( `/market/licence/${ l.id }`, {
						method: 'DELETE',
					} )
				);
				toast( {
					title: __(
						'Licence removed from this site',
						'zestcart-addon-manager'
					),
				} );
			} );
		};
		const external = ( href, label ) =>
			h(
				'a',
				{
					className: 'zc-muted zc-small',
					href,
					target: '_blank',
					rel: 'noreferrer',
				},
				label,
				' ',
				h( Icon, { name: 'external', size: 12 } )
			);
		const keyForm = h(
			'div',
			{ className: 'zc-market-licence' },
			h( TextInput, {
				'aria-label': __( 'Licence key', 'zestcart-addon-manager' ),
				placeholder: __(
					'ZC-XXXX-XXXX-XXXX-XXXX',
					'zestcart-addon-manager'
				),
				value: key,
				onChange: ( v ) => setKey( v.toUpperCase() ),
				error,
			} ),
			h(
				Button,
				{
					variant: licences.length ? 'secondary' : 'primary',
					busy: busy === 'save',
					disabled: ! key,
					onClick: save,
				},
				__( 'Add key', 'zestcart-addon-manager' )
			)
		);
		return h(
			Card,
			{
				title: __( 'Licences', 'zestcart-addon-manager' ),
				description: connection
					? sprintf(
							/* translators: %s: email address. */ __(
								'Connected to %s on zestcart.io. Keys you buy there are added here.',
								'zestcart-addon-manager'
							),
							connection.email
					  )
					: __(
							'Connect your zestcart.io account and your keys are added for you, one for each add-on you bought, or Pro for everything. Or paste a key.',
							'zestcart-addon-manager'
					  ),
				actions: h(
					'div',
					{ className: 'zc-row' },
					external(
						account,
						__( 'Your zestcart.io account', 'zestcart-addon-manager' )
					),
					connection
						? h(
								Fragment,
								null,
								h(
									Button,
									{
										size: 'sm',
										busy: busy === 'sync',
										onClick: sync,
									},
									__( 'Find new keys', 'zestcart-addon-manager' )
								),
								h(
									Button,
									{
										size: 'sm',
										variant: 'ghost',
										busy: busy === 'disconnect',
										onClick: disconnect,
									},
									__( 'Disconnect', 'zestcart-addon-manager' )
								)
						  )
						: h(
								Button,
								{
									size: 'sm',
									variant: 'primary',
									busy: busy === 'connect',
									onClick: connect,
								},
								__(
									'Connect your account',
									'zestcart-addon-manager'
								)
						  )
				),
			},
			licences.length
				? h(
						'ul',
						{ className: 'zc-market-keys' },
						licences.map( ( l ) =>
							h(
								'li',
								{ key: l.id },
								h(
									'div',
									null,
									h(
										'strong',
										null,
										l.name || l.plan || __( 'Licence', 'zestcart-addon-manager' ),
										' '
									),
									h(
										Badge,
										{ tone: l.valid ? 'success' : 'danger' },
										l.valid
											? __( 'Active', 'zestcart-addon-manager' )
											: __( 'Not active', 'zestcart-addon-manager' )
									),
									h(
										'div',
										{ className: 'zc-muted zc-small' },
										h( 'code', null, l.key ),
										' ',
										l.valid ? licenceLine( l ) : l.message
									)
								),
								h(
									Button,
									{
										size: 'sm',
										variant: 'ghost',
										busy: busy === `remove:${ l.id }`,
										onClick: () => remove( l ),
									},
									__( 'Remove from this site', 'zestcart-addon-manager' )
								)
							)
						)
				  )
				: null,
			licences.length && ! adding
				? h(
						Button,
						{
							size: 'sm',
							variant: 'ghost',
							onClick: () => setAdding( true ),
						},
						__( 'Add a key', 'zestcart-addon-manager' )
				  )
				: keyForm
		);
	}
	function ItemCard( {
		item,
		type,
		canModify,
		onAct,
		busy,
		onOpen,
		licenceValid,
	} ) {
		const picture =
			type === 'themes'
				? item.screenshots?.[ 0 ] || item.icon
				: item.icon;
		const action = ( name, label, variant = 'secondary' ) =>
			h(
				Button,
				{
					size: 'sm',
					variant: variant,
					busy: busy === `${ item.slug }:${ name }`,
					disabled: !! busy || ! canModify,
					onClick: () => onAct( item, name ),
				},
				label
			);
		let main;
		if ( item.problem ) {
			main = h(
				'span',
				{
					className: 'zc-muted zc-small',
				},
				h( Icon, {
					name: 'warning',
					size: 14,
				} ),
				' ',
				item.problem
			);
		} else if ( ! item.installed ) {
			main = item.locked
				? h(
						'span',
						{
							className: 'zc-muted zc-small',
						},
						h( Icon, {
							name: 'warning',
							size: 14,
						} ),
						' ',
						item.tier === 'paid' && licenceValid
							? __( 'Not in your licences', 'zestcart-addon-manager' )
							: __( 'Needs a licence', 'zestcart-addon-manager' )
				  )
				: action(
						'install',
						__( 'Install', 'zestcart-addon-manager' ),
						'primary'
				  );
		} else if ( item.update && ! item.locked ) {
			main = action(
				'update',
				sprintf(
					/* translators: %s: item.version */ __(
						'Update to %s',
						'zestcart-addon-manager'
					),
					item.version
				),
				'primary'
			);
		} else if ( ! item.active ) {
			main = action(
				'activate',
				type === 'themes'
					? __( 'Use this theme', 'zestcart-addon-manager' )
					: __( 'Activate', 'zestcart-addon-manager' ),
				'primary'
			);
		} else {
			main = h(
				Badge,
				{
					tone: 'success',
				},
				type === 'themes'
					? __( 'Current theme', 'zestcart-addon-manager' )
					: __( 'Active', 'zestcart-addon-manager' )
			);
		}
		return h(
			'div',
			{
				className: `zc-market-card ${
					type === 'themes' ? 'is-theme' : ''
				}`,
			},
			h(
				'button',
				{
					type: 'button',
					className: 'zc-market-card__media',
					onClick: () => onOpen( item ),
					'aria-label': sprintf(
						/* translators: %s: item.name */ __(
							'About %s',
							'zestcart-addon-manager'
						),
						item.name
					),
				},
				picture
					? h( 'img', {
							src: picture,
							alt: '',
							loading: 'lazy',
					  } )
					: h( Icon, {
							name: type === 'themes' ? 'appearance' : 'market',
							size: 28,
					  } )
			),
			h(
				'div',
				{
					className: 'zc-market-card__body',
				},
				h(
					'div',
					{
						className: 'zc-market-card__title',
					},
					h(
						'button',
						{
							type: 'button',
							className: 'zc-market-card__name',
							onClick: () => onOpen( item ),
						},
						item.name
					),
					h(
						Badge,
						{
							tone: item.tier === 'paid' ? 'warning' : 'neutral',
							dot: false,
						},
						item.tier === 'paid'
							? __( 'Pro', 'zestcart-addon-manager' )
							: __( 'Free', 'zestcart-addon-manager' )
					)
				),
				h(
					'p',
					{
						className: 'zc-market-card__summary',
					},
					item.summary
				),
				h(
					'p',
					{
						className: 'zc-muted zc-small',
					},
					item.category,
					item.category ? ' · ' : '',
					item.installed
						? sprintf(
								/* translators: %s: item.installed */ __(
									'Installed %s',
									'zestcart-addon-manager'
								),
								item.installed
						  )
						: sprintf(
								/* translators: %s: item.version */ __(
									'Version %s',
									'zestcart-addon-manager'
								),
								item.version
						  )
				)
			),
			h(
				'div',
				{
					className: 'zc-market-card__actions',
				},
				main,
				item.installed &&
					item.active &&
					type === 'plugins' &&
					action(
						'deactivate',
						__( 'Deactivate', 'zestcart-addon-manager' ),
						'ghost'
					),
				item.installed &&
					! item.active &&
					action(
						'delete',
						__( 'Remove', 'zestcart-addon-manager' ),
						'ghost'
					)
			)
		);
	}
	function Market( { type } ) {
		const toast = useToast();
		const [ data, setData ] = useState( null );
		const [ error, setError ] = useState( '' );
		const [ category, setCategory ] = useState( '' );
		const [ search, setSearch ] = useState( '' );
		const [ installedOnly, setInstalledOnly ] = useState( false );
		const [ busy, setBusy ] = useState( '' );
		const [ open, setOpen ] = useState( null );
		const load = () =>
			api( `/market/${ type }` )
				.then( ( d ) => {
					setData( d );
					setError( '' );
					if ( d.note ) {
						toast( {
							title: d.note.message,
							tone: d.note.tone === 'error' ? 'danger' : 'success',
						} );
					}
				} )
				.catch( ( e ) => setError( e.message ) );
		useEffect( () => {
			load();
		}, [ type ] ); // eslint-disable-line react-hooks/exhaustive-deps

		const refresh = async () => {
			setBusy( 'refresh' );
			try {
				await api( '/market/refresh', {
					method: 'POST',
				} );
				await load();
				toast( {
					title: __( 'Catalog updated', 'zestcart-addon-manager' ),
				} );
			} catch ( e ) {
				toast( {
					title: __(
						'Couldn’t reach zestcart.io',
						'zestcart-addon-manager'
					),
					body: e.message,
					tone: 'danger',
				} );
			} finally {
				setBusy( '' );
			}
		};
		const act = async ( item, action ) => {
			const words = {
				install: __( 'Installing', 'zestcart-addon-manager' ),
				update: __( 'Updating', 'zestcart-addon-manager' ),
				activate:
					type === 'themes'
						? __( 'Switching theme', 'zestcart-addon-manager' )
						: __( 'Activating', 'zestcart-addon-manager' ),
				deactivate: __( 'Deactivating', 'zestcart-addon-manager' ),
				delete: __( 'Removing', 'zestcart-addon-manager' ),
			};
			// eslint-disable-next-line no-alert
			if (
				action === 'delete' &&
				! window.confirm(
					sprintf(
						/* translators: %s: item.name */ __(
							'Remove %s from this site? Its settings stay in the database.',
							'zestcart-addon-manager'
						),
						item.name
					)
				)
			) {
				return;
			}
			// eslint-disable-next-line no-alert
			if (
				action === 'activate' &&
				type === 'themes' &&
				! window.confirm(
					sprintf(
						/* translators: %s: item.name */ __(
							'Switch your store to %s? Shoppers see the new look straight away.',
							'zestcart-addon-manager'
						),
						item.name
					)
				)
			) {
				return;
			}
			setBusy( `${ item.slug }:${ action }` );
			try {
				const row = await api( `/market/${ item.slug }/${ action }`, {
					method: 'POST',
				} );
				setData( ( d ) => ( {
					...d,
					items: d.items.map( ( x ) =>
						x.slug === row.slug && row.name ? row : x
					),
				} ) );
				toast( {
					title: `${ item.name }: ${
						{
							install: 'installed',
							update: 'updated',
							activate:
								type === 'themes'
									? __(
											'now your theme',
											'zestcart-addon-manager'
									  )
									: 'active',
							deactivate: 'deactivated',
							delete: 'removed',
						}[ action ]
					}`,
				} );
				if ( action === 'delete' ) {
					load();
				}
				// A new or updated plugin may add screens and settings: the next page load picks them up.
			} catch ( e ) {
				toast( {
					title: `${ words[ action ] } ${ item.name } failed`,
					body: e.message,
					tone: 'danger',
				} );
			} finally {
				setBusy( '' );
			}
		};
		const items = data?.items || [];
		const categories = useMemo(
			() =>
				[
					...new Set(
						items.map( ( i ) => i.category ).filter( Boolean )
					),
				].sort(),
			[ items ]
		);
		const shown = items.filter(
			( i ) =>
				( ! category || i.category === category ) &&
				( ! installedOnly || i.installed ) &&
				( ! search ||
					`${ i.name } ${ i.summary } ${ i.category }`
						.toLowerCase()
						.includes( search.toLowerCase() ) )
		);
		const updates = items.filter( ( i ) => i.update && ! i.locked ).length;
		return h(
			Fragment,
			null,
			h( PageHeader, {
				title:
					type === 'themes'
						? __( 'Themes', 'zestcart-addon-manager' )
						: __( 'Plugins', 'zestcart-addon-manager' ),
				description:
					type === 'themes'
						? __(
								'Store designs made for ZestCart, by category. Install them with your zestcart.io licence key: free ones with a free account’s key, Pro ones with Pro.',
								'zestcart-addon-manager'
						  )
						: __(
								'Add-ons we make for ZestCart: more features without changing your store’s core. Install them with your zestcart.io licence key: free ones with a free account’s key, Pro ones with Pro.',
								'zestcart-addon-manager'
						  ),
				actions: h(
					Button,
					{
						variant: 'secondary',
						busy: busy === 'refresh',
						onClick: refresh,
					},
					__( 'Check for new', 'zestcart-addon-manager' )
				),
			} ),
			error &&
				! data &&
				h(
					'div',
					{
						className: 'zc-card',
					},
					h(
						EmptyState,
						{
							icon: 'warning',
							title: __(
								'The catalog isn’t available',
								'zestcart-addon-manager'
							),
						},
						error
					)
				),
			! data &&
				! error &&
				h(
					'div',
					{
						className: 'zc-editor-loading',
					},
					h( 'span', {
						className: 'zc-skeleton',
					} )
				),
			data &&
				h(
					'div',
					{
						className: 'zc-stack',
					},
					h( LicencesCard, {
						licences: data.licences,
						connection: data.connection,
						account: data.account,
						screen: type,
						onChange: ( state ) => {
							setData( ( d ) => ( {
								...d,
								licences: state.licences,
								connection: state.connection,
							} ) );
							load();
						},
					} ),
					! data.can_modify &&
						h(
							'p',
							{
								className: 'zc-field__error',
							},
							h( Icon, {
								name: 'warning',
								size: 14,
							} ),
							' ',
							__(
								'This site doesn’t allow installing or removing plugins and themes (DISALLOW_FILE_MODS), so you can browse only.',
								'zestcart-addon-manager'
							)
						),
					h(
						'div',
						{
							className: 'zc-toolbar',
						},
						h( Tabs, {
							label: __( 'Category', 'zestcart-addon-manager' ),
							value: category,
							onChange: setCategory,
							tabs: [
								{
									value: '',
									label: __(
										'All',
										'zestcart-addon-manager'
									),
									count: items.length,
								},
								...categories.map( ( c ) => ( {
									value: c,
									label: c,
								} ) ),
							],
						} ),
						h(
							'div',
							{
								className: 'zc-row',
							},
							h( Toggle, {
								label: updates
									? sprintf(
											/* translators: %s: number of updates. */ _n(
												'Installed (%s update)',
												'Installed (%s updates)',
												updates,
												'zestcart-addon-manager'
											),
											updates
									  )
									: __(
											'Installed',
											'zestcart-addon-manager'
									  ),
								checked: installedOnly,
								onChange: setInstalledOnly,
							} ),
							h( TextInput, {
								'aria-label': __(
									'Search',
									'zestcart-addon-manager'
								),
								placeholder: __(
									'Search',
									'zestcart-addon-manager'
								),
								value: search,
								onChange: setSearch,
							} )
						)
					),
					shown.length === 0
						? h(
								'div',
								{
									className: 'zc-card',
								},
								h(
									EmptyState,
									{
										icon:
											type === 'themes'
												? 'appearance'
												: 'market',
										title: items.length
											? __(
													'Nothing matches',
													'zestcart-addon-manager'
											  )
											: __(
													'Nothing here yet',
													'zestcart-addon-manager'
											  ),
									},
									items.length
										? __(
												'Try another category or search.',
												'zestcart-addon-manager'
										  )
										: __(
												'New plugins and themes appear here as we publish them.',
												'zestcart-addon-manager'
										  )
								)
						  )
						: h(
								'div',
								{
									className: `zc-market-grid ${
										type === 'themes' ? 'is-themes' : ''
									}`,
								},
								shown.map( ( i ) =>
									h( ItemCard, {
										key: i.slug,
										item: i,
										type: type,
										canModify: data.can_modify,
										busy: busy,
										onAct: act,
										onOpen: setOpen,
										licenceValid: data.licences.some(
											( l ) => l.valid
										),
									} )
								)
						  ),
					h(
						'p',
						{
							className: 'zc-muted zc-market-hire',
						},
						__(
							'Need something made for your store?',
							'zestcart-addon-manager'
						),
						' ',
						h(
							'a',
							{
								href: data.hire_url,
								target: '_blank',
								rel: 'noreferrer',
							},
							__( 'Hire us', 'zestcart-addon-manager' ),
							' ',
							h( Icon, {
								name: 'external',
								size: 12,
							} )
						)
					)
				),
			h(
				Modal,
				{
					open: !! open,
					title: open?.name || '',
					onClose: () => setOpen( null ),
					size: 'lg',
				},
				open &&
					h(
						'div',
						{
							className: 'zc-stack',
						},
						h(
							'p',
							{
								className: 'zc-muted',
							},
							sprintf(
								/* translators: 1: Free or Pro, 2: version number, 3: date. */ __(
									'%1$s · Version %2$s · Updated %3$s',
									'zestcart-addon-manager'
								),
								open.tier === 'paid'
									? __( 'Pro', 'zestcart-addon-manager' )
									: __( 'Free', 'zestcart-addon-manager' ),
								open.version,
								fmtDate( open.updated_at )
							),
							open.requires?.zestcart
								? sprintf(
										/* translators: %s: open.requires.zestcart */ __(
											' · Needs ZestCart %s+',
											'zestcart-addon-manager'
										),
										open.requires.zestcart
								  )
								: ''
						),
						( open.description || open.summary )
							.split( /\n\s*\n/ )
							.map( ( p, n ) =>
								h(
									'p',
									{
										key: n,
										style: {
											margin: 0,
										},
									},
									p
								)
							),
						open.screenshots?.length > 0 &&
							h(
								'div',
								{
									className: 'zc-market-shots',
								},
								open.screenshots.map( ( s ) =>
									h( 'img', {
										key: s,
										src: s,
										alt: '',
										loading: 'lazy',
									} )
								)
							),
						open.changelog &&
							h(
								Fragment,
								null,
								h(
									'h4',
									{
										style: {
											margin: '8px 0 0',
										},
									},
									__( 'What’s new', 'zestcart-addon-manager' )
								),
								h(
									'p',
									{
										className: 'zc-pre',
										style: {
											margin: 0,
										},
									},
									open.changelog
								)
							)
					)
			)
		);
	}

	screens.register( 'addon-manager/market', Market );
} )();
