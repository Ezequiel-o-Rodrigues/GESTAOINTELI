import unittest

from scripts.ponte_impressao import montar_ticket, texto_impressora, validar_destino


class ImpressaoTicketTests(unittest.TestCase):
    def setUp(self):
        self.job = {
            "setor": "cozinha",
            "tipo": "preparo",
            "comanda": {"id": 42, "mesa_numero": "7", "cliente_nome": "João"},
            "itens": [{"quantidade": 2, "nome": "Café especial"}],
        }

    def test_ticket_has_order_and_ascii_item_text(self):
        ticket = montar_ticket(self.job).decode("ascii")

        self.assertIn("COZINHA", ticket)
        self.assertIn("COMANDA #42", ticket)
        self.assertIn("MESA 7", ticket)
        self.assertIn("2x Cafe especial", ticket)
        self.assertNotIn("ã", ticket)

    def test_cancel_ticket_is_marked(self):
        self.job["tipo"] = "cancelamento"

        self.assertIn("CANCELAMENTO - COZINHA", montar_ticket(self.job).decode("ascii"))

    def test_local_printer_address_is_accepted(self):
        self.assertEqual(
            validar_destino({"endereco_ip": "192.168.1.50", "porta": 9100}),
            ("192.168.1.50", 9100),
        )

    def test_public_printer_address_is_rejected(self):
        with self.assertRaises(ValueError):
            validar_destino({"endereco_ip": "8.8.8.8", "porta": 9100})

    def test_control_characters_are_removed_from_product_text(self):
        self.assertEqual(texto_impressora("item\x1b@ perigoso"), "item @ perigoso")


if __name__ == "__main__":
    unittest.main()
