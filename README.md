# Meros CRM

Salesforce integrations, external models and CRM form actions for Meros Framework.

## Documentation

- [CRM readiness, writes, flows and background queues](https://github.com/mirror-and-mountain/meros-docs/blob/main/packages/meros-crm/README.md)
- [Package developer testing](https://github.com/mirror-and-mountain/meros-docs/blob/main/framework/testing/package-developers.md)

Detailed documentation is maintained in [meros-docs](https://github.com/mirror-and-mountain/meros-docs).

## Testing before a pull request or release

Run `composer test` and `composer test:integration` from a source checkout with
development dependencies. From a consuming theme, also run:

```sh
wp meros:test settings --all --provider=meros_crm
wp meros:test integrations --all --provider=meros_crm
```

These checks use isolated WordPress and a dedicated test database. They verify
registration, not live Salesforce credentials/connectivity, and do not replace
flow, queue and connector regression tests. See the
[testing workflow](https://github.com/mirror-and-mountain/meros-docs/blob/main/framework/testing/README.md)
for setup and CI/release gates.

## License

MIT.
