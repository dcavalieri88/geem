# TCPDF

GEEM Hub usa TCPDF per generare i PDF e si aspetta il file:

```text
libs/tcpdf/tcpdf.php
```

TCPDF non e incluso in questo repository. Scarica una release ufficiale TCPDF,
verifica checksum e licenza GNU LGPL v3, poi copia il contenuto della libreria
in questa cartella in modo che `tcpdf.php` si trovi nel percorso indicato.

La cartella e esclusa da Git, salvo questo README, per evitare di ridistribuire
una copia non aggiornata della libreria.
