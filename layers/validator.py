"""Validator layer — fixed skeleton, customizable rules.

Layer dependency rule: validation needs input. No input = explicit error,
never silently pass. Rules come from config so each shop can customize
without breaking the system structure.
"""


class ValidationError(Exception):
    pass


DEFAULT_RULES = {
    "message_required_fields": ["message_id", "channel", "channel_account_id", "customer", "type", "timestamp"],
    "catalog_price_must_be_number": True,
}


def validate_message(message, rules=None):
    rules = {**DEFAULT_RULES, **(rules or {})}
    if not message:
        raise ValidationError("validator: no message input")
    missing = [f for f in rules["message_required_fields"] if message.get(f) in (None, "")]
    if missing:
        raise ValidationError(f"message missing fields: {', '.join(missing)}")
    if not (message.get("customer") or {}).get("id"):
        raise ValidationError("message missing customer.id")
    return True


def validate_catalog(catalog, rules=None):
    rules = {**DEFAULT_RULES, **(rules or {})}
    if not catalog:
        raise ValidationError("validator: no catalog input")
    for product in catalog.get("products", []):
        price = product.get("price")
        if rules["catalog_price_must_be_number"] and price is not None and not isinstance(price, (int, float)):
            raise ValidationError(
                f"product {product.get('id', '?')}: price must be a number, got {price!r}"
            )
    return True
