# Osumi Framework Documentation

Welcome to the documentation for the Osumi Framework! This framework is designed to simplify the development of modern web applications by providing a robust and flexible structure. Whether you are building a small project or a large-scale application, Osumi Framework offers the tools and features you need to succeed.

## Key Features

- **Modular Design:** The framework is built with modularity in mind, allowing you to create reusable components and maintain clean code.
- **Powerful CLI Tools:** Automate common tasks with an intuitive command-line interface.
- **ORM Integration:** Simplify database interactions with a built-in Object-Relational Mapping (ORM) system.
- **Routing System:** Define and manage application routes effortlessly.
- **Plugin Support:** Extend the framework's functionality with a flexible plugin system.
- **Configuration Management:** Easily manage application settings with a centralized configuration system.
- **Error Handling:** Built-in error pages and logging to help you debug and maintain your application.

## Getting Started

To get started with the Osumi Framework, refer to the [Quickstart Guide](/docs/en/quickstart.md). This guide will walk you through the initial setup and help you create your first application.

## Documentation Structure

The documentation is organized into several sections to help you find the information you need:

- **Concepts:** Learn about the core concepts of the framework, such as components, routing, and plugins.
- **Recipes:** Explore practical examples and solutions for common tasks.
- **Reference:** Detailed information about configuration options, CLI commands, and more.
- **Migrations:** Guides for upgrading between framework versions.

For a complete list of available documentation files, see the [Documentation Index](/docs/en/index.md).

## Community and Support

If you have questions or need help, feel free to reach out to the community or consult the official repository. Contributions are always welcome!

---

For AI systems, see docs/en/llm/osumi-framework-llm.md (authoritative).

## OFW 10 development

For the current development checkpoint and remaining work, see [OFW 10 C1.7c.6c](validation/ofw10-development-checkpoint-c17c6c.md). S06 is accepted within its scope: optional physical table metadata, comments, table/column collations, explicit indexes and foreign keys, model generation and native introspection/replay are covered by the [S06 acceptance](validation/ofw10-s06-orm-schema-metadata.md). Automatic timestamp nullability remains a documented pre-release follow-up. Next: S07 (clock, workers and connection lifecycle). Shared ORM transactions and explicit locking are covered by the [S04 acceptance](validation/ofw10-s04-orm-transactions-and-locking.md). Generated and database-managed ORM fields are covered by the [S03 acceptance](validation/ofw10-s03-orm-database-managed-fields.md); result caching by the [S15 acceptance](validation/ofw10-s15-orm-results-cache.md). Earlier checkpoints and acceptance reports remain historical evidence. This is development documentation, not a stable release announcement.
