
# Importing BLAST analyses

!!! warning "Under Development"

    This documentation is still being developed as this module is being upgraded.

Performing the BLAST search
---------------------------

One way to produce the BLAST xml file is to run the appropriate NCBI BLAST
program on your own computer. If you don't already have BLAST+ installed,
[See the NCBI documentation](https://www.ncbi.nlm.nih.gov/books/NBK569861/) for installation instructions.

There are two steps: creating the BLAST database, and performing the BLAST search.

You can download existing compiled BLAST databases, [for example from NCBI](https://www.ncbi.nlm.nih.gov/books/NBK569850/),
or if you want to create your own database locally from your own FASTA file, 
[NCBI has documentation here describing how to do this](https://www.ncbi.nlm.nih.gov/books/NBK569841/).

The command to run the BLAST search will use one of the
[blast commands as described here](https://www.ncbi.nlm.nih.gov/books/NBK569839/).

See the [NCBI quick start page](https://www.ncbi.nlm.nih.gov/books/NBK569856/)
for an overview of how to run these commands.

For example:
``` bash
blastn -query my.genes.fna -db /blastdbs/nt -outfmt 5 -out my.blast.xml
```

!!! important Generate output in xml format
    This module requires that the blast output be in xml format.
    To do so, you will need to include this parameter when running your blast search: `-outfmt 5`.

!!! hint Compressed input files not supported
    The BLAST programs do not support using compressed files as input.
    Make sure your FASTA files have not been compressed with gzip or other programs.
    If they were compressed, you will have to temporarily uncompress them first.
    However, you can compress the xml output file with gzip if desired.

Importing the query FASTA file into your site
---------------------------------------------

If you have not already done so, you will want to import the query sequences, referencing an analysis describing them.
We will assume you already have the organism entered on your site, but if not, navigate to
**Tripal → Tripal Content → + Add Tripal Content**
select "Organism", and enter the appropriate information and save.

Now you can create an analysis describing how you generated the query sequences. Navigate to
**Tripal → Tripal Content → + Add Tripal Content**
and select "Analysis". Enter appropriate information and save.

After that is created, you can import your FASTA file using the FASTA importer. Navigate to
**Tripal → Data Loaders → Chado FASTA File Loader**
and specify the Analysis and Organism.
Sequence type depends on what you have in your FASTA file.
 - If you have protein sequences, you might select "polypeptide (SO:0000104)".
 - If you have mRNA sequences, you might select "mRNA (SO:0000234)".
 - If you have gene sequences including introns, you might select "gene (SO:0000704)".
 - If you have genomic sequences, you might select "DNA (SO:0000352)".

!!! note
    This module adds a Polypeptide content type when it is installed.

Adding a reference to a BLAST Database to your site
---------------------------------------------------

A BLAST analysis involves running the NCBI blast+ program using a set of sequences,
and looking for matches in some database. A database is simply a collection of
multiple sequences. The collection can be relatively small, or it can be enormous
such as the NCBI nr and [ExPASy SwissProt](https://www.expasy.org/resources/uniprotkb-swiss-prot)
databases.

The first step is to create a record in chado referencing the BLAST database that you
used for performing the BLAST search, even if it is a database that you created locally.

In Tripal, creating a database is done by a site administrator by navigating to 
**Tripal → Tripal Terms → Manage External Databases**
and then clicking on **+ Add a new database**.

As an example, suppose we have a genome assembly with gene prediction protein sequences,
and we performed a `blastp` analysis of those predictions using the ExPASy SwissProt database.

We could then use the following values for adding the SwissProt database:

  | Field Name | Value |
  |------------|-------|
  | External Database Name | ExPASy Swiss-Prot |
  | Database Description | A curated protein sequence database which strives to provide a high level of annotation, a minimal level of redundancy and high level of integration with other databases |
  | Database URL | https://expasy.org/sprot/ |
  | Database URL prefix | https://www.uniprot.org/uniprot/ |

!!! note
    The URL prefix is important here, as it will allow you to include links to the
    hit (subject) sequences later.

Adding a Database cross-reference record
----------------------------------------

Organizations such as NCBI or ExPASy contain many different blast databases,
and different versions of those databases which are updated periodically.
We want to create a specific cross-reference to the exact database and version
that we used for our BLAST search.
Navigate to
**Tripal → Tripal Terms → Manage Database Cross References**
and then clicking on **Add a new database cross reference**.

  | Field Name | Value | Notes |
  |------------|-------|-------|
  | External Database Name | ExPASy Swiss-Prot | This matches the database record that we just created |
  | External Database Accession | Release 2026_03 | This specifies which version of the database was used |
  | External Database Accession Version |  | can be left blank |
  | External Database Accession Description |  | can be left blank |

Adding an Analysis record for the BLAST search
----------------------------------------------

We need a way to describe to a site user how the BLAST analysis was performed,
what query sequence set was used, and what database was it compared to.
We do so using the "Analysis" content type.
Navigate to **Tripal → Content → + Add Tripal Content**
then select **BLAST Results**. An example:

  | Field Name | Value | Notes |
  |------------|-------|-------|
  | Name | Blast analysis of the Tripalus genome assembly to Swiss-Prot 2026_03 |  |
  | Description | UniProtKB Release 2026_03 consists of 150,006,383 entries |  |
  | Software Name | blastp |  |
  | Software Version | 2.17.0+ |  |
  | Algorithm | BLAST | |
  | Data Source Name | Tripalus gene prediction analysis | an example, you would likely want the name of your query sequences here |
  | Data Source Version | | optional |
  | Data Source URI | | optional |
  | Database Reference Annotations | ExPASy Swiss-Prot:Release 2026_03 | First select database, then select the accession |
  | Relationship | Tripalus gene prediction analysis | An example. You should link to a separate analysis describing your genome assembly or gene prediction. A possible vocabulary term to use would be `BLAST results (format:1333)`, and check the "Reverse" checkbox. |

Import the BLAST XML results
----------------------------

1. First navigate to the importer form **Tripal → Data Loaders → Chado BLAST XML results loader** and the importer page will be presented.
In the first section of this form you will provide the location of your xml file.
There are multiple methods for providing the results file: via an upload interface,
specifying a remote URL, or a file path that is local to the server.
![First section of the importer form](importing_1.png)

2. Specify the analysis you created for this BLAST run.

3. Specify the database you created.

4. "Blast XML file extension" is only used if you are importing an entire directory of blast output files
   that are stored directly on your web server.

5. "Number of hits to be parsed" can be used to limit the number of blast hits that are imported.
   For some sequences, the number of hits may be quite large, so this allows you to create a limit
   in these cases.

6. "Query Name RE" is important to link the query sequence to an existing sequence feature on your Tripal site.
   The default is to extract the first "word" up to the first white space from the FASTA header line.
   This works well for most situations.

7. "Query Type" is only needed if you have multiple sequence features on your site with the exact same name.
   For example, you might have both a mRNA and a protein sequence feature that both have the same name.
   The term entered here can be used to select the correct one.

!!! hint
    To determine the term used by a content type, navigate to
    **Tripal → Page Structure** and click "Edit" for the content type of interest.
    The term will be listed under "Controlled Vocabulary Term".

8. "Use Unique Name" is important if your sequence feature name and uniquename are different.
   This will depend on the sequences that you have imported into your site.

!!! note
    Despite its name, "uniquename" may be duplicated for features from different organisms,
    or for features of different types. For example, gene and mRNA records could have the
    same unique name.
