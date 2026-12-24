# UI (separate from main system)

Customer + admin pages live here, NOT in core/adapters. UI talks to the system only through HTTP APIs. Deleting this folder must not break the AI system; channels (Messenger/WhatsApp) are separate connectors, see ../connectors/.
