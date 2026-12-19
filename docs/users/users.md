
# Guiding Your Users

From the perspective of a user, there is only one new element to consider, the blast hits visualization.

Here is an example of how the entire field might appear on a gene page:

![Example of entire field appearance](appearance_1.png)

The field has several parts. The top section provides a link to the analysis that produced these BLAST results.
The user can click on it to view that analysis page.

![Blast results field header](appearance_2.png)

Then the next section presents a graphical overview of the BLAST hits as aligned to the query sequence, in this case the gene.
The user can zoom in to a subset of the original query sequence using their mouse as shown in this image.

![Blast graphical overview](appearance_3.png)

The bottom section shows a table with the various BLAST hits.

![Blast hit table](appearance_4.png)

If the database has been configured correctly, the **Match Name** is a clickable link to that specific
hit sequence at the external database.

![5](appearance_5.png)

The **Details** button provides a pop-up window with the full sequence alignment of that BLAST hit.
This pop-up window can be closed either by clicking the &times; or by clicking anywhere outside the window.

![6](appearance_6.png)

And at the base is a pager. If there are more blast hits than the configured limit (default is 10), then the user
can navigate to subsequent pages and view the remaining BLAST hits.

![7](appearance_7.png)
