"""Il contratto con il webapp (app/contract.py)."""
import json
import unittest

from . import _env  # noqa: F401

from pydantic import ValidationError

from app import contract
from app.routers.analysis import CompareRequest


def _objects(node, where):
    """Ogni oggetto con campi dichiarati, anche dentro liste e alternative."""
    if isinstance(node, dict):
        if "properties" in node:
            yield where, node
        for key, value in node.items():
            yield from _objects(value, f"{where}.{key}")
    elif isinstance(node, list):
        for i, value in enumerate(node):
            yield from _objects(value, f"{where}[{i}]")


class ContractTest(unittest.TestCase):
    def test_file_matches_the_code(self):
        self.assertEqual(json.loads(contract.PATH.read_text(encoding="utf-8")), contract.describe(),
                         "contract.json non è aggiornato: da python-service, python -m app.contract")
        self.assertEqual(contract.PATH.read_text(encoding="utf-8"), contract.render())

    def test_every_request_refuses_unknown_fields(self):
        requests = contract.describe()["requests"]
        self.assertGreater(len(requests), 20)
        loose = [where for path, schema in requests.items() for where, node in _objects(schema, path)
                 if node.get("additionalProperties") is not False]
        self.assertEqual(loose, [], "modelli che non derivano da EngineRequest")

    def test_a_misspelled_field_is_an_error(self):
        with self.assertRaises(ValidationError) as caught:
            CompareRequest(capture_a_path="raw/a.png", capture_b_path="raw/b.png", treshold=50)
        self.assertEqual(caught.exception.errors()[0]["loc"], ("treshold",))


if __name__ == "__main__":
    unittest.main()
